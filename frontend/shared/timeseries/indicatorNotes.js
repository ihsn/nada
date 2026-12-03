/**
 * Data notes for indicator chart/table views (published from the Metadata Editor).
 *
 * The chart API (`/api/timeseries/data/{idno}/chart`) returns per record
 * `notes: { FOOTNOTE_COLUMN: [note IDs], _matched: ['#<n>'] }` (_matched = notes whose scope covers the record),
 * each note once in `notes: { key: { note, type, type_label, scope } }`, notes on all data in `table_notes` and
 * notes that cover every record of the view in `view_notes` (both listed without markers).
 * Markers are numbered 1..n per view in order of first appearance; each note is listed once.
 * Note IDs are internal: they are never shown to readers.
 * Mirrors the editor's vue-indicator-notes-util.js.
 */

/**
 * Note categories (CL_NOTE_TYPE codes) that flag the values they are attached to in charts and tables.
 * Only notes marked on individual values flag them; notes listed for the whole view do not.
 */
export const CATEGORY_FLAGS = {
  ANOMALY: { key: 'anomaly', label: 'Anomaly', color: '#e65100', background: '#fff3e0', pointStyle: 'rectRot', icon: 'mdi-rhombus' },
};

/** Flag of a note entry ({ type }), or null. */
export function noteFlag(entry) {
  const code = entry && entry.type ? String(entry.type).toUpperCase() : '';
  return (code && CATEGORY_FLAGS[code]) || null;
}

/** Flag for a value from its note IDs (first flagged note wins), or null. */
export function categoryFlag(ids, dictionary) {
  if (!ids || !ids.length || !dictionary) return null;
  for (const id of ids) {
    const flag = noteFlag(dictionary[id]);
    if (flag) return flag;
  }
  return null;
}

/** Category label shown before a note's text, or '' for general notes and notes without a category. */
export function noteTypeLabel(entry) {
  if (!entry || !entry.type || entry.type === 'GENERAL') return '';
  return entry.type_label ? String(entry.type_label) : String(entry.type);
}

/** Notes listed under a view without markers: notes on all data, then notes covering every record of the view. */
export function unmarkedNotes(tableNotes, viewNotes) {
  return [...(Array.isArray(tableNotes) ? tableNotes : []), ...(Array.isArray(viewNotes) ? viewNotes : [])];
}

/**
 * Draw flagged values differently: a larger diamond point on line charts, an outline on bars.
 * Datasets carry `noteFlags[i]` (flag or null); datasets without flags are left unchanged.
 */
export function applyChartFlags(datasets, isBar) {
  for (const ds of datasets || []) {
    const flags = ds.noteFlags || [];
    if (!flags.some(Boolean)) continue;
    const n = ds.data.length;
    if (isBar) {
      const border = Array.isArray(ds.borderColor) ? ds.borderColor : null;
      const width = typeof ds.borderWidth === 'number' ? ds.borderWidth : 0;
      ds.borderColor = Array.from({ length: n }, (_, i) => (flags[i] ? flags[i].color : border ? border[i] : ds.borderColor));
      ds.borderWidth = Array.from({ length: n }, (_, i) => (flags[i] ? 3 : width));
      ds.borderSkipped = false;
      continue;
    }
    const radius = typeof ds.pointRadius === 'number' ? ds.pointRadius : 3;
    const hover = typeof ds.pointHoverRadius === 'number' ? ds.pointHoverRadius : radius + 2;
    const color = ds.borderColor;
    ds.pointStyle = Array.from({ length: n }, (_, i) => (flags[i] ? flags[i].pointStyle : 'circle'));
    ds.pointRadius = Array.from({ length: n }, (_, i) => (flags[i] ? Math.max(radius, 2) + 3 : radius));
    ds.pointHoverRadius = Array.from({ length: n }, (_, i) => (flags[i] ? hover + 3 : hover));
    ds.pointBackgroundColor = Array.from({ length: n }, (_, i) => (flags[i] ? flags[i].color : color));
    ds.pointBorderColor = Array.from({ length: n }, (_, i) => (flags[i] ? '#ffffff' : color));
    ds.pointBorderWidth = Array.from({ length: n }, (_, i) => (flags[i] ? 1.5 : 1));
  }
}

/** Unique note IDs of one record, in footnote-column order then ID order. */
export function cellNoteIds(record) {
  const out = [];
  const notes = record && record.notes;
  if (!notes || typeof notes !== 'object') return out;
  for (const col of Object.keys(notes)) {
    const ids = notes[col];
    if (!Array.isArray(ids)) continue;
    for (const raw of ids) {
      const id = String(raw).trim();
      if (id !== '' && !out.includes(id)) out.push(id);
    }
  }
  return out;
}

/**
 * Numbering for one view.
 * @param {Record<string, { note?: string, type?: string, type_label?: string }>} dictionary
 */
export function createNoteNumbering(dictionary) {
  const dict = dictionary && typeof dictionary === 'object' ? dictionary : {};
  const numberById = new Map();
  const order = [];
  return {
    /** Ascending marker numbers for a cell's IDs (assigns new numbers on first use). */
    markers(ids) {
      const nums = [];
      for (const id of ids || []) {
        if (!numberById.has(id)) {
          order.push(id);
          numberById.set(id, order.length);
        }
        const n = numberById.get(id);
        if (!nums.includes(n)) nums.push(n);
      }
      return nums.sort((a, b) => a - b);
    },
    /** Notes used in this view: [{ number, id, text, missing, typeLabel, flag }] in marker order. */
    list() {
      return order.map((id, i) => {
        const entry = dict[id];
        const text = entry && entry.note != null ? String(entry.note) : '';
        return { number: i + 1, id, text, missing: text.trim() === '', typeLabel: noteTypeLabel(entry), flag: noteFlag(entry) };
      });
    },
  };
}

/** "1,3" for superscripts. */
export function formatMarkers(numbers) {
  return (numbers || []).join(',');
}

/** "n. text" lines for marker numbers, using a view's notes list. */
export function noteLines(numbers, notesList, missingText, maxLength = 0) {
  const byNumber = new Map((notesList || []).map((n) => [n.number, n]));
  return (numbers || []).map((num) => {
    const note = byNumber.get(num);
    let text = note ? (note.missing ? missingText : note.text) : '';
    if (maxLength && text.length > maxLength) text = `${text.slice(0, maxLength - 3)}...`;
    return `${num}. ${text}`;
  });
}

/**
 * Number the notes of a pivot model (rows, then columns, as displayed) and return a copy whose rows carry
 * `noteMarkers: { colKey: number[] }` and `noteFlags: { colKey: flag }` (flagged cells only), plus the notes
 * list for the view.
 * @param {object|null} model result of pivotIndicatorTable (rows may carry `noteIds: { colKey: string[] }`)
 * @param {Record<string, { note?: string }>} dictionary
 */
export function applyPivotNotes(model, dictionary) {
  if (!model) return { model, notes: [] };
  const numbering = createNoteNumbering(dictionary);
  const leafColumns = model.leafColumns || [];
  const bodySections = (model.bodySections || []).map((section) => ({
    ...section,
    rows: (section.rows || []).map((row) => {
      if (!row.noteIds) return row;
      const noteMarkers = {};
      const noteFlags = {};
      for (const col of leafColumns) {
        const ids = row.noteIds[col.key];
        if (ids && ids.length) {
          noteMarkers[col.key] = numbering.markers(ids);
          const flag = categoryFlag(ids, dictionary);
          if (flag) noteFlags[col.key] = flag;
        }
      }
      return { ...row, noteMarkers, noteFlags };
    }),
  }));
  return { model: { ...model, bodySections }, notes: numbering.list() };
}
