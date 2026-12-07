const fieldAliases = new Map([
  ["keyword", "keyword"],
  ["keywords", "keyword"],
  ["term", "keyword"],
  ["query", "keyword"],
  ["searchvolume", "searchVolume"],
  ["volume", "searchVolume"],
  ["difficulty", "difficulty"],
  ["kd", "difficulty"],
  ["cpc", "cpc"],
  ["intent", "intent"],
  ["device", "device"],
  ["location", "location"],
  ["country", "location"],
  ["language", "language"],
  ["targetpage", "targetPage"],
  ["url", "targetPage"],
  ["status", "status"],
  ["source", "source"],
]);

export function parseKeywordCsv(input) {
  const text = String(input ?? "").replace(/^\uFEFF/, "").trim();
  if (!text) return [];
  const firstLine = text.split(/\r?\n/, 1)[0] ?? "";
  const delimiter = firstLine.includes("\t") && !firstLine.includes(",") ? "\t" : ",";
  const rows = [];
  let row = [];
  let value = "";
  let quoted = false;

  const pushCell = () => {
    row.push(value.trim());
    value = "";
  };
  const pushRow = () => {
    pushCell();
    if (row.some(Boolean)) rows.push(row);
    row = [];
  };

  for (let i = 0; i < text.length; i += 1) {
    const char = text[i];
    if (char === '"' && (quoted || !value.trim())) {
      if (quoted && text[i + 1] === '"') {
        value += '"';
        i += 1;
      } else {
        quoted = !quoted;
      }
    } else if (!quoted && char === delimiter) {
      pushCell();
    } else if (!quoted && (char === "\r" || char === "\n")) {
      if (char === "\r" && text[i + 1] === "\n") i += 1;
      pushRow();
    } else {
      value += char;
    }
  }

  if (quoted) throw new Error("CSV contains an unclosed quoted field");
  pushRow();
  if (!rows.length) return [];

  const headers = rows[0].map((name) => fieldAliases.get(name.toLowerCase().replace(/[ _-]+/g, "")));
  if (!headers.includes("keyword")) {
    return rows.map(([keyword]) => ({ keyword })).filter((item) => item.keyword);
  }

  return rows
    .slice(1)
    .map((cells) => Object.fromEntries(headers.flatMap((header, index) => (header && cells[index] ? [[header, cells[index]]] : []))))
    .filter((item) => item.keyword);
}

export function safeCsvCell(value) {
  if (value === null || value === undefined) return "";
  let text = String(value);
  // Neutralize spreadsheet formula injection (=, +, -, @, tab, CR) unless plain signed number
  if (/^[=+\-@\t\r]/.test(text) && !/^-?\d+(?:\.\d+)?$/.test(text.trim())) {
    text = `'${text}`;
  }
  return /[",\r\n]/.test(text) ? `"${text.replaceAll('"', '""')}"` : text;
}

export function exportKeywordsCsv(keywords, columns) {
  const lines = [columns.join(",")];
  for (const keyword of keywords) {
    lines.push(columns.map((column) => safeCsvCell(keyword[column])).join(","));
  }
  return lines.join("\n");
}
