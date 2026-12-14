"use strict";

const el = (id) => document.getElementById(id);
const term = el("semester");
const club = el("club");
const filter = el("filter");
const predikats = [["4", "Sangat Baik"], ["3", "Baik"], ["2", "Cukup"], ["1", "Kurang"]];
const collator = new Intl.Collator("id", { numeric: true });
let token = "";
let state = { semester: "", club: "", detail: "", rows: [] };
let busy = false;

function message(text = "", error = false, id = "edit-status") {
  const target = el(id);
  target.hidden = !text;
  target.textContent = text;
  target.dataset.error = String(error);
}

async function api(path, data) {
  const headers = { Authorization: "Bearer " + token };
  const options = { headers, credentials: "omit", cache: "no-store" };
  if (data !== undefined) {
    options.method = "POST";
    headers["Content-Type"] = "application/json";
    options.body = JSON.stringify(data);
  }
  const response = await fetch("/api/grades/" + path, options);
  if (!response.ok) {
    throw new Error(await response.text() || "Permintaan gagal.");
  }
  return response.json();
}

function dirtyRows() {
  return state.rows.filter(({ saved, grade, description, initialDescription }) =>
    grade.value !== (saved.grade ?? "") || description.value !== initialDescription);
}

function controls() {
  const dirty = dirtyRows();
  el("save").disabled = busy || !dirty.length;
  el("dirty-count").textContent = dirty.length ? dirty.length + " baris diubah" : "";
  for (const element of [term, club, filter, el("reload"), el("lock"), el("unlock").querySelector("button")]) {
    element.disabled = busy;
  }
  for (const { grade, description } of state.rows) {
    grade.disabled = busy;
    description.disabled = busy;
  }
}

async function request(action, target = "edit-status") {
  if (busy) return;
  busy = true;
  message("", false, target);
  controls();
  try {
    await action();
  } catch (error) {
    message(error.message || "Editor tidak dapat dihubungi.", true, target);
  } finally {
    busy = false;
    controls();
  }
}

function discard() {
  return !dirtyRows().length || window.confirm("Buang perubahan nilai yang belum disimpan?");
}

function optionList(target, choices, placeholder) {
  target.replaceChildren(new Option(placeholder, ""), ...choices.map(({ id, name }) => new Option(name, id)));
}

function clearRoster(text) {
  state.detail = "";
  state.rows = [];
  el("rows").replaceChildren();
  el("grades").hidden = true;
  filter.value = "";
  el("summary").textContent = text;
}

async function showClubs(semester) {
  const list = semester ? await api(encodeURIComponent(semester)) : [];
  state.semester = semester;
  state.club = "";
  optionList(club, list, "Pilih ekskul");
  clearRoster(list.length ? "Pilih ekstrakurikuler untuk menampilkan daftar anggota." : "Belum ada ekstrakurikuler.");
}

function showFilter() {
  const query = filter.value.trim().toLocaleLowerCase("id");
  let visible = 0;
  for (const { saved, row } of state.rows) {
    row.hidden = ![saved.name, saved.class].some((value) => value.toLocaleLowerCase("id").includes(query));
    if (!row.hidden) visible++;
  }
  if (!state.detail) return;
  el("summary").textContent = !state.rows.length ? "Belum ada anggota yang cocok dengan rombel reguler."
    : query ? visible + " dari " + state.rows.length + " anggota" : state.rows.length + " anggota dari semua rombel";
}

function showRoster(data) {
  state.detail = data.detail;
  el("rows").replaceChildren();
  const members = data.members.sort((a, b) => collator.compare(a.class, b.class) || collator.compare(a.name, b.name));
  state.rows = members.map((saved) => {
    const row = document.createElement("tr");
    row.insertCell().textContent = saved.name;
    row.insertCell().textContent = saved.class || "—";
    const grade = document.createElement("select");
    grade.setAttribute("aria-label", "Predikat " + saved.name);
    grade.add(new Option("Pilih predikat", ""));
    for (const [value, label] of predikats) grade.add(new Option(label, value));
    if (saved.grade && !predikats.some(([value]) => value === saved.grade)) {
      grade.add(new Option(saved.grade + " (nilai lama)", saved.grade, false, true));
    }
    grade.value = saved.grade ?? "";
    row.insertCell().append(grade);
    const description = document.createElement("textarea");
    description.setAttribute("aria-label", "Deskripsi " + saved.name);
    description.rows = 2;
    description.value = saved.description ?? "";
    row.insertCell().append(description);
    [grade, description].forEach((input) => input.addEventListener("input", controls));
    el("rows").append(row);
    return { saved, row, grade, description, initialDescription: description.value };
  });
  el("grades").hidden = !members.length;
  showFilter();
}

function endpoint(id = state.club) {
  return encodeURIComponent(state.semester) + "/" + encodeURIComponent(id);
}

el("unlock").addEventListener("submit", (event) => {
  event.preventDefault();
  request(async () => {
    token = el("token").value.trim();
    const semesters = await api("semesters");
    const defaultSemester = semesters[0]?.id ?? "";
    await showClubs(defaultSemester);
    optionList(term, semesters, "Pilih semester");
    term.value = defaultSemester;
    el("token").value = "";
    el("access").hidden = true;
    el("workspace").hidden = false;
    el("lock").hidden = false;
    club.focus();
  }, "status");
});

term.addEventListener("change", () => {
  const next = term.value;
  if (!discard()) { term.value = state.semester; return; }
  request(() => showClubs(next)).then(() => { term.value = state.semester; });
});

club.addEventListener("change", () => {
  const next = club.value;
  if (!discard()) { club.value = state.club; return; }
  request(async () => {
    state.club = next;
    clearRoster(next ? "Memuat anggota…" : "Pilih ekstrakurikuler.");
    if (next) {
      try {
        showRoster(await api(endpoint()));
      } catch (error) {
        el("summary").textContent = "Daftar anggota belum tersedia.";
        club.value = "";
        state.club = "";
        throw error;
      }
    }
  });
});

filter.addEventListener("input", showFilter);
el("reload").addEventListener("click", () => {
  if (discard()) request(async () => showRoster(await api(endpoint())));
});

el("grades").addEventListener("submit", (event) => {
  event.preventDefault();
  const edits = dirtyRows();
  if (!edits.length) return;
  const invalid = edits.find(({ grade }) => !predikats.some(([value]) => value === grade.value));
  if (invalid) {
    filter.value = "";
    showFilter();
    invalid.grade.focus();
    message("Pilih predikat untuk " + invalid.saved.name + ".", true);
    return;
  }
  request(async () => {
    const changes = edits.map(({ saved, grade, description, initialDescription }) => ({
      member: saved.id, regular: saved.regular, student: saved.student, stamp: saved.stamp, grade: grade.value,
      description: description.value === initialDescription ? undefined : description.value,
    }));
    const count = await api(endpoint(), { detail: state.detail, changes });
    try {
      showRoster(await api(endpoint()));
      message(count + " nilai tersimpan di e-Rapor.");
    } catch {
      clearRoster("Nilai tersimpan. Pilih ulang ekstrakurikuler untuk memuat daftar.");
      state.club = "";
      club.value = "";
      message(count + " nilai tersimpan di e-Rapor.");
    }
  });
});

el("lock").addEventListener("click", () => {
  if (!discard()) return;
  token = "";
  state.semester = state.club = "";
  clearRoster("");
  [term, club].forEach((input) => input.replaceChildren());
  el("workspace").hidden = true;
  el("access").hidden = false;
  el("lock").hidden = true;
  message();
  el("token").focus();
});

window.addEventListener("beforeunload", (event) => {
  if (dirtyRows().length) event.preventDefault();
});
