const fields = new Map([
  "keyword", "searchVolume", "difficulty", "cpc", "intent", "device",
  "location", "language", "targetPage", "status", "source",
].map((field) => [field.toLowerCase(), field]));

export function parseKeywordCsv(input) {
  const text = String(input ?? "").replace(/^\uFEFF/, "").trim();
  if (!text) return [];
  const delimiter = text.split(/\r?\n/, 1)[0].includes("\t") ? "\t" : ",";
  const rows = [];
  let row = [], value = "", quoted = false;
  const cell = () => { row.push(value.trim()); value = ""; };
  const line = () => { cell(); if (row.some(Boolean)) rows.push(row); row = []; };
  for (let i = 0; i < text.length; i += 1) {
    const char = text[i];
    if (char === '"' && (quoted || !value.trim())) {
      if (quoted && text[i + 1] === '"') { value += '"'; i += 1; }
      else quoted = !quoted;
    } else if (!quoted && char === delimiter) cell();
    else if (!quoted && (char === "\r" || char === "\n")) {
      if (char === "\r" && text[i + 1] === "\n") i += 1;
      line();
    } else value += char;
  }
  if (quoted) throw new Error("CSV contains an unclosed quoted field");
  line();
  if (!rows.length) return [];
  const headers = rows[0].map((name) => fields.get(name.toLowerCase().replace(/[ _-]/g, "")));
  if (!headers.includes("keyword")) return rows.map(([keyword]) => ({ keyword }));
  return rows.slice(1).map((cells) => Object.fromEntries(headers.flatMap((header, i) =>
    header && cells[i] ? [[header, cells[i]]] : [],
  )));
}
