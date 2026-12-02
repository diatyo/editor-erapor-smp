"use strict";

const byId = (id) => document.getElementById(id);
const controls = new Map();
let token = "";
let selectedId = "";
let student = null;
let original = new Map();
let busy = false;
let conflict = false;
let activeQuery = "";
let activeClass = "";
let page = 1;
let pages = 1;

function showMessage(text = "", error = false, target = "message") {
  const message = byId(target);
  message.hidden = !text;
  message.textContent = text;
  message.dataset.error = String(error);
}

function hasEdits() {
  return student !== null && [...controls].some(([key, input]) => input.value !== original.get(key));
}

function renderControls() {
  byId("save").disabled = busy || conflict || !hasEdits();
  byId("reset").disabled = busy || !hasEdits();
  byId("reload").hidden = !conflict;
  byId("reload").disabled = busy;
  controls.forEach((input) => { input.disabled = busy; });
  byId("lock").disabled = busy;
  document.querySelectorAll("#results button, #search input, #search button, #search select, #unlock button")
    .forEach((element) => { element.disabled = busy; });
  byId("previous").disabled = busy || page <= 1;
  byId("next").disabled = busy || page >= pages;
}

async function api(path, data) {
  const headers = { Authorization: "Bearer " + token };
  const options = { headers, cache: "no-store", credentials: "omit" };
  if (data !== undefined) {
    headers["Content-Type"] = "application/json";
    options.method = "POST";
    options.body = JSON.stringify(data);
  }
  const response = await fetch(path, options);
  if (!response.ok) {
    const error = new Error(await response.text());
    error.status = response.status;
    throw error;
  }
  return response.status === 204 ? null : response.json();
}

async function perform(operation, target = "message") {
  if (busy) return;
  busy = true;
  showMessage("", false, target);
  renderControls();
  try {
    await operation();
  } catch (error) {
    if (error.status === 401) {
      lock();
      showMessage("Kode akses tidak cocok atau editor telah dimulai ulang.", true);
    } else {
      conflict = conflict || error.status === 409;
      showMessage(error.status ? error.message : "Tidak dapat menghubungi editor. Periksa jendela program.", true, target);
    }
  } finally {
    busy = false;
    renderControls();
  }
}

function lock() {
  token = "";
  byId("token").value = "";
  byId("query").value = "";
  byId("results").replaceChildren();
  byId("search-status").textContent = "";
  byId("pagination").hidden = true;
  byId("clear-search").hidden = true;
  activeQuery = "";
  activeClass = "";
  byId("class-filter").replaceChildren(new Option("Semua kelas", ""));
  byId("class-semester").textContent = "";
  page = pages = 1;
  clearStudent();
  byId("access").hidden = false;
  byId("workspace").hidden = true;
  byId("lock").hidden = true;
  byId("token").focus();
}

function clearStudent() {
  student = null;
  selectedId = "";
  conflict = false;
  original.clear();
  controls.forEach((input) => { input.value = ""; });
  showMessage("", false, "edit-message");
  byId("student-name").textContent = "";
  byId("student-id").textContent = "";
  byId("edit").hidden = true;
  byId("empty").hidden = false;
}

function idLabel(person) {
  return "NIS " + person.nis + " · NISN " + (person.nisn || "—");
}

function loadForm(record) {
  student = record;
  conflict = false;
  byId("student-name").textContent = record.values.nm_siswa;
  byId("student-id").textContent = idLabel(record.values);
  for (const [key, input] of controls) {
    const value = record.values[key] ?? "";
    if (input instanceof HTMLSelectElement) {
      input.querySelector("[data-legacy]")?.remove();
      if (![...input.options].some((option) => option.value === value)) {
        const option = new Option(value + " (data saat ini)", value);
        option.dataset.legacy = "true";
        input.add(option);
      }
    }
    input.value = value;
    original.set(key, input.value);
  }
  byId("empty").hidden = true;
  byId("edit").hidden = false;
}

function buildForm(definitions) {
  controls.clear();
  byId("fields").replaceChildren();
  let group = "";
  let grid;
  for (const field of definitions) {
    if (field.group !== group) {
      group = field.group;
      const section = document.createElement("fieldset");
      const title = document.createElement("legend");
      title.textContent = group;
      grid = document.createElement("div");
      grid.className = "field-grid";
      section.append(title, grid);
      byId("fields").append(section);
    }
    const wrapper = document.createElement("div");
    const label = document.createElement("label");
    const id = "field-" + field.key;
    label.htmlFor = id;
    label.textContent = field.label;
    let input;
    if (field.kind === "gender" || field.options?.length) {
      input = document.createElement("select");
      input.add(new Option("Belum diisi", ""));
      if (field.kind === "gender") {
        input.add(new Option("Laki-laki", "L"));
        input.add(new Option("Perempuan", "P"));
      } else {
        for (const label of field.options) input.add(new Option(label, label));
      }
    } else if (field.kind === "address") {
      input = document.createElement("textarea");
      input.rows = 2;
      wrapper.className = "wide";
    } else {
      input = document.createElement("input");
      input.type = field.kind === "phone" ? "tel" : field.kind === "date" ? "date" : "text";
      if (field.kind === "number") input.inputMode = "numeric";
      if (field.kind === "date") {
        input.min = "0001-01-01";
        input.max = "9999-12-31";
      }
    }
    input.id = id;
    input.required = field.required;
    input.autocomplete = "off";
    input.addEventListener("input", renderControls);
    controls.set(field.key, input);
    wrapper.append(label, input);
    grid.append(wrapper);
  }
}

async function loadPage(query, requestedPage, className = activeClass) {
  const result = await api("/api/search", { query, page: requestedPage, class_name: className || null });
  activeQuery = query;
  activeClass = className;
  page = result.page;
  pages = result.pages;
  byId("clear-search").hidden = !activeQuery && !activeClass;
  const options = [...result.class_options].sort(new Intl.Collator("id-ID", { numeric: true }).compare);
  if (activeClass && !options.includes(activeClass)) options.push(activeClass);
  const classes = byId("class-filter");
  classes.replaceChildren(new Option("Semua kelas", ""), ...options.map((name) => new Option(name, name)));
  classes.value = activeClass;
  byId("class-semester").textContent = result.semester ? "Semester " + result.semester : "Belum ada kelas reguler.";
  byId("results").replaceChildren();
  byId("search-status").textContent = result.total
    ? new Intl.NumberFormat("id-ID").format(result.total) + " siswa"
    : "Siswa tidak ditemukan.";
  byId("pagination").hidden = pages <= 1;
  byId("page-label").textContent = "Halaman " + page + " dari " + pages;
  for (const person of result.students) {
    const item = document.createElement("li");
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = person.name;
    if (person.id === selectedId) button.setAttribute("aria-current", "true");
    const ids = document.createElement("small");
    ids.textContent = idLabel(person);
    const classTag = document.createElement("span");
    classTag.className = "class-tag";
    classTag.textContent = person.classes.length ? person.classes.join(", ") : "Belum ada kelas di semester ini";
    button.append(ids, classTag);
    button.addEventListener("click", () => {
      if (selectedId === person.id || !discardEdits()) return;
      perform(async () => {
        const record = await api("/api/student/" + person.id);
        selectedId = person.id;
        byId("results").querySelector("[aria-current]")?.removeAttribute("aria-current");
        button.setAttribute("aria-current", "true");
        showMessage("", false, "edit-message");
        loadForm(record);
        byId("student-name").setAttribute("tabindex", "-1");
        byId("student-name").focus();
      });
    });
    item.append(button);
    byId("results").append(item);
  }
  byId("results").scrollTop = 0;
}

function discardEdits() {
  return !hasEdits() || window.confirm("Buang perubahan yang belum disimpan?");
}

byId("unlock").addEventListener("submit", (event) => {
  event.preventDefault();
  perform(async () => {
    token = byId("token").value.trim();
    const definitions = await api("/api/fields");
    await loadPage("", 1);
    buildForm(definitions);
    byId("token").value = "";
    byId("access").hidden = true;
    byId("workspace").hidden = false;
    byId("lock").hidden = false;
  }).then(() => {
    if (!byId("workspace").hidden) byId("query").focus();
  });
});

byId("lock").addEventListener("click", () => {
  if (discardEdits()) {
    lock();
    showMessage();
  }
});

byId("search").addEventListener("submit", (event) => {
  event.preventDefault();
  perform(() => loadPage(byId("query").value.trim(), 1, byId("class-filter").value));
});
byId("clear-search").addEventListener("click", () => {
  perform(async () => {
    await loadPage("", 1, "");
    byId("query").value = "";
  });
});
byId("class-filter").addEventListener("change", () => {
  const filter = byId("class-filter");
  perform(() => loadPage(byId("query").value.trim(), 1, filter.value))
    .then(() => { filter.value = activeClass; });
});
byId("previous").addEventListener("click", () => perform(() => loadPage(activeQuery, page - 1)));
byId("next").addEventListener("click", () => perform(() => loadPage(activeQuery, page + 1)));

byId("reset").addEventListener("click", () => {
  controls.forEach((input, key) => { input.value = original.get(key); });
  if (!conflict) showMessage("", false, "edit-message");
  renderControls();
});
byId("reload").addEventListener("click", () => {
  if (!discardEdits()) return;
  perform(async () => loadForm(await api("/api/student/" + selectedId)), "edit-message");
});
byId("edit").addEventListener("submit", (event) => {
  event.preventDefault();
  if (!hasEdits() || conflict) return;
  perform(async () => {
    const changes = Object.fromEntries(
      [...controls].filter(([key, input]) => input.value !== original.get(key))
        .map(([key, input]) => [key, input.value])
    );
    loadForm(await api("/api/student/" + selectedId, { changes, version: student.version }));
    showMessage("Perubahan tersimpan di database e-Rapor.", false, "edit-message");
    if (["nm_siswa", "nis", "nisn"].some((key) => Object.hasOwn(changes, key))) {
      try {
        await loadPage(activeQuery, page);
      } catch {
        showMessage("Perubahan tersimpan. Cari kembali untuk memperbarui daftar.", false, "edit-message");
      }
    }
  }, "edit-message");
});
