(() => {
  "use strict";
  const $ = window.jQuery;
  const activity = document.getElementById("kls_ekskul");
  const regular = document.getElementById("kelas");
  const target = document.getElementById("table-data");
  const term = document.getElementById("semesterke");
  const adminToken = target?.dataset.adminToken;
  if (!activity || !target || !term || (!adminToken && (!$ || !regular))) return;

  const oldPage = new URL(window.location.href);
  oldPage.pathname = oldPage.pathname.replace(/input_nilai_ekskul_v2\/?$/, "input_nilai_ekskul");
  oldPage.search = oldPage.hash = "";
  const heading = node("h5", "Input Ekskul Semua Rombel", "mb-3");
  const regularRow = regular?.closest("tr");
  if (regularRow) regularRow.hidden = true;
  activity.removeAttribute("onchange");
  if (!adminToken) activity.closest("table")?.before(heading);
  const filter = node("input", "", "form-control");
  filter.type = "search";
  filter.placeholder = "Cari nama atau rombel";
  filter.setAttribute("aria-label", filter.placeholder);
  const save = node("button", "Simpan perubahan", "btn btn-primary");
  const download = node("button", "Unduh format impor", "btn btn-outline-primary");
  const upload = node("button", "Impor nilai", "btn btn-outline-primary");
  const file = node("input");
  file.type = "file";
  file.accept = ".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";
  file.hidden = true;
  const reload = node("button", "Muat ulang", "btn btn-outline-secondary");
  const back = node("a", "Halaman per rombel", "btn btn-outline-secondary");
  back.href = oldPage.href;
  save.type = download.type = upload.type = reload.type = "button";
  const actions = node("div", "", "d-flex flex-wrap gap-2 align-items-center mb-3");
  actions.append(filter, save, download, upload, file, reload);
  if (!adminToken) actions.append(back);
  const status = node("p", "", "mb-3");
  status.setAttribute("role", "status");
  const panel = node("div", "", "table-responsive");
  const table = node("table", "", "table table-bordered align-middle");
  const head = table.createTHead().insertRow();
  for (const label of ["Siswa", "Rombel", "Predikat", "Deskripsi"]) {
    const column = node("th", label);
    column.scope = "col";
    head.append(column);
  }
  const body = table.createTBody();
  panel.append(table);
  target.replaceChildren(actions, status, panel);
  const classOrder = new Intl.Collator("id", { numeric: true });
  const gradeLevel = { VII: 7, VIII: 8, IX: 9 };
  const academicTerm = /\b20\d{2}\/20\d{2}\s+(?:Ganjil|Genap)\b/i.exec(document.body.textContent)?.[0]
    .replace(/\s+/g, " ") ?? "";
  const excel = window.EraporEkskulExcel;
  let active = "";
  let rows = [];
  let busy = false;
  let adminEditable = false;

  function node(tag, text = "", css = "") {
    const element = document.createElement(tag);
    element.textContent = text;
    if (css) element.className = css;
    return element;
  }

  function report(text, error = false) {
    status.textContent = text;
    status.classList.toggle("text-danger", error);
  }

  function post(route, data, dataType) {
    return new Promise((resolve, reject) => {
      $.ajax({
        url: new URL(route, oldPage).href,
        method: "POST", data, dataType, timeout: 30000,
        success: resolve,
        error: (xhr) => reject(new Error(xhr.status === 403
          ? "Permintaan ditolak. Pastikan kamu masih login sebagai pembina."
          : serverMessage(xhr.responseJSON) || "e-Rapor gagal merespons (" + (xhr.status || "koneksi") + ").")),
      });
    });
  }

  function serverMessage(response) {
    return typeof response?.message === "string"
      ? response.message.replace(/<[^>]*>/g, "").trim().slice(0, 280) : "";
  }

  async function adminRequest(action, payload = {}) {
    const response = await fetch(window.location.href, {
      method: "POST", credentials: "same-origin", cache: "no-store",
      headers: { "Content-Type": "application/json", "X-Ekskul-CSRF": adminToken },
      body: JSON.stringify({ action, activity: active, ...payload }),
    });
    const result = await response.json().catch(() => null);
    if (!response.ok || !result) {
      throw new Error(serverMessage(result) || "e-Rapor gagal memproses permintaan admin. Cek sesi dan coba lagi.");
    }
    return result;
  }

  function adminGroups(data) {
    if (!Array.isArray(data.members)) throw new Error("Daftar anggota ekskul tidak lengkap.");
    const groups = new Map();
    for (const row of data.members) {
      if (!groups.has(row.regular)) {
        groups.set(row.regular, { group: { id: row.regular, name: row.class || "Rombel" }, form: { members: new Map() } });
      }
      const predikat = node("select");
      for (const [value, label] of [["", "Pilih Nilai"], ["4", "Sangat Baik"], ["3", "Baik"], ["2", "Cukup"], ["1", "Kurang"]]) {
        predikat.add(new Option(label, value));
      }
      predikat.value = row.grade || "";
      const deskripsi = node("textarea");
      deskripsi.value = row.description ?? "";
      groups.get(row.regular).form.members.set(row.member, {
        id: row.member, name: row.name, person: row.person, detail: data.detail,
        nisn: row.nisn ?? "", nis: row.nis ?? "", stamp: row.stamp, predikat, deskripsi,
      });
    }
    return [...groups.values()].sort((a, b) => classOrder.compare(a.group.name, b.group.name));
  }

  function changed(row) {
    return row.predikat.value !== row.grade || row.deskripsi.value !== row.description;
  }

  function controls() {
    const readOnly = adminToken && !adminEditable;
    save.disabled = busy || readOnly || !rows.some(changed);
    download.disabled = upload.disabled = busy || readOnly || !rows.length || !excel || !window.ExcelJS;
    reload.disabled = busy || !active;
    activity.disabled = busy;
    filter.disabled = busy || !rows.length;
    rows.forEach((row) => { row.predikat.disabled = row.deskripsi.disabled = busy || readOnly; });
  }

  function workbookContext() {
    return { activity: active, label: activity.selectedOptions[0].text.trim(), term: academicTerm || term.value };
  }

  function showFilter() {
    const search = filter.value.trim().toLowerCase();
    for (const row of rows) row.element.hidden =
      ![row.name, row.className].some((text) => text.toLowerCase().includes(search));
  }

  function readForm(html, group, selected) {
    const document = new DOMParser().parseFromString(html, "text/html");
    const form = document.querySelector("#frm-ekkul");
    if (!form) {
      document.querySelectorAll("script,style").forEach((element) => element.remove());
      if (/^Batal Tambah\s*Data Kosong\.?$/i.test(document.body.textContent.replace(/\s+/g, " ").trim())) {
        return null;
      }
      throw new Error("Form nilai rombel " + group.name + " tidak dikenali. Cek kembali sesi e-Rapor.");
    }
    const members = new Map();
    for (const predikat of form.querySelectorAll("select[name^='nilai']")) {
      const suffix = /^nilai(\d+)$/.exec(predikat.name)?.[1];
      if (!suffix) continue;
      const id = form.elements.namedItem("anggota_rombel_id" + suffix)?.value;
      const person = form.elements.namedItem("peserta_didik_id" + suffix)?.value;
      const ekskul = form.elements.namedItem("ekskul_rombel_id" + suffix)?.value;
      const deskripsi = form.elements.namedItem("deskripsi" + suffix);
      const cells = predikat.closest("tr")?.cells;
      const name = cells?.[1]?.textContent.trim();
      const nisn = cells?.[2]?.textContent.trim() ?? "";
      const nis = cells?.[3]?.textContent.trim() ?? "";
      const detail = form.querySelector(`[name="id_kelas_ekskul${suffix}"]`)?.value ?? "";
      if (!id || !person || ekskul !== selected || !name || !deskripsi || members.has(id)) {
        throw new Error("Format anggota rombel " + group.name + " tidak sesuai.");
      }
      members.set(id, { id, person, detail, name, nisn, nis, predikat, deskripsi });
    }
    if (!members.size || Number(form.elements.namedItem("jumnilai")?.value) !== members.size) {
      throw new Error("Jumlah anggota rombel " + group.name + " tidak sesuai.");
    }
    const regularId = form.elements.namedItem("idrombel")?.value;
    if (regularId !== group.id) throw new Error("Form dikembalikan untuk rombel yang berbeda.");
    return { form, members };
  }

  async function fetchClass(group, selected) {
    const html = await post("buka_inputekskul", {
      idkelas: group.id, idkelaseks: selected, semesterke: term.value,
    }, "html");
    return readForm(html, group, selected);
  }

  function draw(groups) {
    body.replaceChildren();
    rows = [];
    for (const { group, form } of groups) {
      for (const member of form?.members.values() ?? []) {
        const element = body.insertRow();
        element.insertCell().textContent = member.name;
        element.insertCell().textContent = group.name;
        const predikat = node("select", "", "form-select");
        predikat.setAttribute("aria-label", "Predikat " + member.name);
        for (const option of member.predikat.options) {
          predikat.add(new Option(option.text, option.value));
        }
        predikat.value = member.predikat.value;
        const deskripsi = node("textarea", "", "form-control");
        deskripsi.setAttribute("aria-label", "Deskripsi " + member.name);
        deskripsi.rows = 2;
        deskripsi.value = member.deskripsi.value;
        element.insertCell().append(predikat);
        element.insertCell().append(deskripsi);
        predikat.addEventListener("change", controls);
        deskripsi.addEventListener("input", controls);
        rows.push({ element, group, id: member.id, person: member.person, detail: member.detail, stamp: member.stamp,
          name: member.name, nisn: member.nisn, nis: member.nis,
          className: group.name, predikat, deskripsi, grade: predikat.value, description: deskripsi.value });
      }
    }
    panel.hidden = !rows.length;
    showFilter();
  }

  function canLeave() {
    return !rows.some(changed) || window.confirm("Buang perubahan nilai yang belum disimpan?");
  }

  async function load(selected) {
    busy = true;
    controls();
    active = selected;
    adminEditable = false;
    draw([]);
    try {
      if (!selected) { report("Pilih ekstrakurikuler untuk menampilkan daftar anggota."); return; }
      report("Memuat daftar rombel…");
      let notice = "";
      if (adminToken) {
        const data = await adminRequest("roster");
        adminEditable = data.editable === true && !!data.detail;
        notice = typeof data.notice === "string" ? data.notice : "";
        draw(adminGroups(data));
      } else {
        const list = await post("pilihkelas", { idjenis: selected }, "json");
        if (!Array.isArray(list)) throw new Error("Daftar rombel dari e-Rapor tidak dikenali.");
        const groups = new Map();
        for (const row of list) {
          if (!row.rombongan_belajar_id || !row.nm_kelas) throw new Error("Salah satu rombel tidak lengkap.");
          groups.set(row.rombongan_belajar_id, { id: row.rombongan_belajar_id, name: row.nm_kelas });
        }
        const result = [];
        const level = (name) => gradeLevel[/^(VII|VIII|IX)(?:[.\s-]|$)/i.exec(name)?.[1]?.toUpperCase()] ?? 0;
        const sorted = [...groups.values()].sort((a, b) => level(a.name) - level(b.name) || classOrder.compare(a.name, b.name));
        for (const group of sorted) {
          report("Memuat rombel " + (result.length + 1) + " dari " + groups.size + "…");
          result.push({ group, form: await fetchClass(group, selected) });
        }
        draw(result);
      }
      const count = new Set(rows.map(({ group }) => group.id)).size;
      const summary = rows.length ? rows.length + " anggota dari " + count + " rombel." : "Belum ada anggota ekskul yang cocok.";
      report(notice ? `${summary} ${notice}` : summary);
    } catch (error) {
      report(error.message, true);
    } finally {
      busy = false;
      controls();
    }
  }

  activity.addEventListener("change", () => {
    if (canLeave()) load(activity.value); else activity.value = active;
  });
  reload.addEventListener("click", () => { if (canLeave()) load(active); });
  filter.addEventListener("input", showFilter);
  download.addEventListener("click", async () => {
    if (download.disabled) return;
    busy = true;
    controls();
    try {
      const context = workbookContext();
      const contents = await excel.create(rows, context);
      const url = URL.createObjectURL(new Blob([contents], {
        type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      }));
      const link = node("a");
      link.href = url;
      const name = `${context.label}-${context.term}`.replace(/[^\p{L}\p{N}.-]+/gu, "-").slice(0, 90);
      link.download = `Format-Nilai-Ekskul-${name}.xlsx`;
      link.click();
      window.setTimeout(() => URL.revokeObjectURL(url), 30000);
      report(`Format Excel untuk ${rows.length} anggota siap. Isi predikat dan deskripsi, lalu klik Impor nilai.`);
    } catch {
      report("Format Excel gagal dibuat. Muat ulang halaman dan coba lagi.", true);
    } finally {
      busy = false;
      controls();
    }
  });
  upload.addEventListener("click", () => file.click());
  file.addEventListener("change", async () => {
    const selected = file.files[0];
    file.value = "";
    if (!selected || upload.disabled) return;
    busy = true;
    controls();
    report("Memeriksa file Excel…");
    try {
      const edits = await excel.read(selected, rows, workbookContext());
      edits.forEach(({ row, grade, description }) => {
        row.predikat.value = grade;
        row.deskripsi.value = description;
        row.element.classList.add("table-primary");
      });
      if (edits.length) {
        filter.value = "";
        showFilter();
      }
      report(edits.length ? `${edits.length} nilai dimuat ke tabel. Periksa baris berwarna, lalu klik Simpan perubahan.`
        : "Tidak ada perubahan nilai dari file ini.");
    } catch (error) {
      report(error.message, true);
    } finally {
      busy = false;
      controls();
    }
  });
  function markSaved(row) {
    row.grade = row.predikat.value;
    row.description = row.deskripsi.value;
    row.element.classList.remove("table-primary");
  }

  async function saveAdmin(dirty) {
    const response = await adminRequest("save", { detail: dirty[0].detail, changes: dirty.map((row) => ({
      member: row.id, person: row.person, regular: row.group.id, stamp: row.stamp,
      grade: row.predikat.value, description: row.deskripsi.value,
    })) });
    if (!dirty.every((row) => typeof response.stamps?.[row.id] === "string")) {
      throw new Error("Status simpan belum dapat dikonfirmasi. Muat ulang dan periksa nilai sebelum mencoba lagi.");
    }
    for (const row of dirty) {
      row.stamp = response.stamps[row.id];
      markSaved(row);
    }
    return dirty.length;
  }

  save.addEventListener("click", async () => {
    if (busy || (adminToken && !adminEditable)) return;
    const dirty = rows.filter(changed);
    if (!dirty.length) return;
    const empty = dirty.find((row) => !["1", "2", "3", "4"].includes(row.predikat.value));
    if (empty) {
      filter.value = "";
      showFilter();
      report("Pilih predikat untuk " + empty.name + " sebelum menyimpan.", true);
      empty.predikat.focus();
      return;
    }
    busy = true;
    controls();
    let saved = 0;
    try {
      if (adminToken) {
        report("Menyimpan perubahan nilai…");
        saved = await saveAdmin(dirty);
        report(saved + " perubahan nilai tersimpan di e-Rapor.");
        return;
      }
      const byGroup = new Map();
      for (const row of dirty) {
        if (!byGroup.has(row.group.id)) byGroup.set(row.group.id, []);
        byGroup.get(row.group.id).push(row);
      }
      const submissions = [];
      for (const edits of byGroup.values()) {
        const group = edits[0].group;
        const fresh = await fetchClass(group, active);
        if (!fresh) throw new Error("Daftar anggota " + group.name + " berubah. Muat ulang halaman.");
        for (const row of edits) {
          const before = fresh.members.get(row.id);
          if (!before || before.person !== row.person || before.detail !== row.detail || before.predikat.value !== row.grade
            || before.deskripsi.value !== row.description) {
            throw new Error("Nilai atau keanggotaan " + group.name + " berubah. Muat ulang halaman.");
          }
          before.predikat.value = row.predikat.value;
          before.deskripsi.value = row.deskripsi.value;
        }
        submissions.push({ group, edits, data: $(fresh.form).serialize() });
      }
      for (const { group, edits, data } of submissions) {
        report("Menyimpan " + group.name + "…");
        const response = await post("simpannilai_ekskul", data, "json");
        if (response?.type !== "success") {
          const reason = serverMessage(response);
          throw new Error("Simpan rombel " + group.name + " belum dikonfirmasi." + (reason ? " " + reason : ""));
        }
        for (const row of edits) {
          markSaved(row);
          saved++;
        }
      }
      report(saved + " perubahan nilai tersimpan di e-Rapor.");
    } catch (error) {
      report(saved + " perubahan sudah dikonfirmasi. " + error.message, true);
    } finally {
      busy = false;
      controls();
    }
  });
  window.addEventListener("beforeunload", (event) => {
    if (rows.some(changed)) event.preventDefault();
  });
  load(activity.value);
})();
