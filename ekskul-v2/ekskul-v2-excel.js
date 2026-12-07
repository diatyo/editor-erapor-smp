(() => {
  "use strict";

  const headers = ["Nama Siswa", "Rombel", "NISN", "NIS", "Predikat", "Deskripsi",
    "ID Anggota", "Predikat Awal", "Deskripsi Awal"];
  const headingRow = 3;
  const workbookVersion = "erapor-ekskul-semua-rombel-1";
  const maxFileSize = 5 * 1024 * 1024;
  const maxDescription = 32767;
  const normDescription = (value) => value.replace(/\r\n?/g, "\n");
  const choices = (row) => [...row.predikat.options].filter((option) => /^[1-4]$/.test(option.value));
  const labelFor = (row, code) => choices(row).find((option) => option.value === code)?.text.trim() ?? "";
  const rowKey = (row) => JSON.stringify([row.group.id, row.id, row.person, row.detail]);

  async function create(rows, context) {
    const workbook = new window.ExcelJS.Workbook();
    const sheet = workbook.addWorksheet("Nilai Ekskul", { views: [{ state: "frozen", ySplit: headingRow }] });
    sheet.columns = [34, 15, 17, 14, 20, 65, 14, 14, 14].map((width) => ({ width }));
    for (let index = 7; index <= 9; index++) sheet.getColumn(index).hidden = true;
    sheet.mergeCells("A1:F1");
    sheet.getCell("A1").value = `${context.label} | ${context.term}`;
    sheet.getCell("A1").font = { size: 15, bold: true, color: { argb: "FF18374D" } };
    sheet.mergeCells("A2:F2");
    sheet.getCell("A2").value = "Isi Predikat dan Deskripsi, lalu unggah file ini di halaman ekskul yang sama.";
    sheet.getRow(headingRow).values = headers;
    sheet.getRow(headingRow).eachCell((cell) => {
      cell.font = { bold: true, color: { argb: "FFFFFFFF" } };
      cell.fill = { type: "pattern", pattern: "solid", fgColor: { argb: "FF18374D" } };
    });
    for (const row of rows) {
      const label = labelFor(row, row.grade);
      const record = sheet.addRow([row.name, row.className, row.nisn, row.nis, label, row.description,
        rowKey(row), row.grade, row.description]);
      for (const index of [3, 4, 5, 6]) record.getCell(index).numFmt = "@";
      record.getCell(6).alignment = { wrapText: true, vertical: "top" };
      const options = choices(row).map((option) => option.text.trim());
      if (options.length && options.every((option) => option && !/[",\r\n]/.test(option))) {
        record.getCell(5).dataValidation = { type: "list", allowBlank: true, showErrorMessage: true,
          errorStyle: "stop", errorTitle: "Predikat tidak valid", error: "Pilih predikat dari daftar.",
          formulae: ['"' + options.join(",") + '"'] };
      }
    }
    sheet.autoFilter = `A${headingRow}:F${headingRow + rows.length}`;
    const metadata = workbook.addWorksheet("Konteks");
    metadata.addRow([workbookVersion, context.activity, context.term]);
    metadata.state = "veryHidden";
    return workbook.xlsx.writeBuffer();
  }

  function text(cell, allowNumber = false) {
    if (cell.value === null) return "";
    if (typeof cell.value === "string") return cell.value;
    if (allowNumber && typeof cell.value === "number" && Number.isInteger(cell.value)) return String(cell.value);
    throw new Error("isi sel harus berupa teks atau predikat yang tersedia.");
  }

  function gradeCode(row, value) {
    const normalized = value.toLowerCase();
    return choices(row).find((option) => option.value === value || option.text.trim().toLowerCase() === normalized)?.value;
  }

  async function read(file, rows, context) {
    if (!/\.xlsx$/i.test(file.name) || !file.size || file.size > maxFileSize) {
      throw new Error("Pilih file .xlsx maksimal 5 MB.");
    }
    const data = new Uint8Array(await file.arrayBuffer());
    const signature = data.subarray(0, 4);
    if (signature.join(",") !== "80,75,3,4") throw new Error("Berkas bukan Excel .xlsx yang valid.");
    const workbook = new window.ExcelJS.Workbook();
    try {
      await workbook.xlsx.load(data);
    } catch {
      throw new Error("File Excel gagal dibaca. Simpan ulang sebagai .xlsx atau unduh format baru.");
    }
    const sheet = workbook.getWorksheet("Nilai Ekskul");
    const metadata = workbook.getWorksheet("Konteks");
    if (!sheet || metadata?.getCell("A1").value !== workbookVersion
      || headers.some((header, index) => sheet.getRow(headingRow).getCell(index + 1).value !== header)) {
      throw new Error("Gunakan format impor yang diunduh dari halaman Ekskul Semua Rombel.");
    }
    if (metadata.getCell("B1").value !== context.activity || metadata.getCell("C1").value !== context.term) {
      throw new Error("Ekskul atau semester pada file berbeda dari halaman ini.");
    }

    const members = new Map(rows.map((row) => [rowKey(row), row]));
    if (members.size !== rows.length) throw new Error("Ada ID anggota ganda. Muat ulang daftar ekskul.");
    const seen = new Set();
    const edits = [];
    const errors = [];
    let errorCount = 0;
    sheet.eachRow((record, number) => {
      if (number <= headingRow) return;
      try {
        const value = text(record.getCell(5), true).trim();
        const description = normDescription(text(record.getCell(6)));
        const key = text(record.getCell(7));
        if (!key && !value && !description.trim()) return;
        if (!key || seen.has(key)) throw new Error("ID anggota hilang atau muncul lebih dari sekali.");
        seen.add(key);
        if (!value && !description.trim()) return;
        const row = members.get(key);
        if (!row || text(record.getCell(1)) !== row.name || text(record.getCell(2)) !== row.className) {
          throw new Error("anggota atau rombel berbeda dari daftar saat ini. Unduh format baru.");
        }
        const grade = gradeCode(row, value);
        if (!grade) throw new Error("pilih predikat yang valid.");
        if (description.length > maxDescription || /[\u0000-\u0008\u000b\u000c\u000e-\u001f]/.test(description)) {
          throw new Error("deskripsi terlalu panjang atau berisi karakter yang tidak didukung.");
        }
        const initialGrade = text(record.getCell(8));
        const initialDescription = normDescription(text(record.getCell(9)));
        if (grade === initialGrade && description === initialDescription) return;
        if (grade === row.predikat.value && description === normDescription(row.deskripsi.value)) return;
        if (row.grade !== initialGrade || normDescription(row.description) !== initialDescription) {
          throw new Error("nilai sudah berubah sejak format diunduh. Unduh format baru.");
        }
        if (row.grade !== row.predikat.value || row.description !== row.deskripsi.value) {
          throw new Error("ada perubahan manual yang belum disimpan untuk siswa ini.");
        }
        edits.push({ row, grade, description });
      } catch (error) {
        if (errors.length < 4) errors.push(`Baris ${number} ${error.message}`);
        errorCount++;
      }
    });
    if (errorCount) throw new Error(`${errorCount} baris perlu diperbaiki. ${errors.join(" ")}`);
    return edits;
  }

  window.EraporEkskulExcel = { create, read };
})();
