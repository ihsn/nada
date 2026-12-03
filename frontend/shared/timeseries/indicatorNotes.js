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

/** Most separate periods or series named in a note's "where" before it is summarized. */
const NOTE_WHERE_MAX_ITEMS = 4;

/** Position of a period on its own calendar (years, half-years, quarters, months), or null for other formats. */
function periodOrdinal(t) {
  const s = String(t).trim().toUpperCase();
  let m;
  if ((m = /^(\d{4})$/.exec(s))) return { freq: 'A', n: Number(m[1]) };
  if ((m = /^(\d{4})-?S([12])$/.exec(s))) return { freq: 'S', n: Number(m[1]) * 2 + Number(m[2]) };
  if ((m = /^(\d{4})-?Q([1-4])$/.exec(s))) return { freq: 'Q', n: Number(m[1]) * 4 + Number(m[2]) };
  if ((m = /^(\d{4})-?M?(\d{2})$/.exec(s))) return { freq: 'M', n: Number(m[1]) * 12 + Number(m[2]) };
  return null;
}

/**
 * Whether period b directly follows period a: by the calendar when both are years, half-years, quarters or
 * months of the same frequency (so 1990 and 1995 never join, even when nothing lies between them on the axis),
 * else by their positions on the axis.
 */
function periodsAdjacent(a, b, posA, posB) {
  const pa = periodOrdinal(a);
  const pb = periodOrdinal(b);
  if (pa && pb && pa.freq === pb.freq) return pb.n === pa.n + 1;
  return posA >= 0 && posB === posA + 1;
}

/**
 * Where a numbered chart note is marked in a view, from its plotted points: e.g. "2018–2020",
 * "Australia: 2019; Victoria: 2015–2016" or, on a single-period bar chart, "Australia, Victoria".
 * Leaves out what the view fixes: series names when one series is plotted, the period on a single-period chart.
 *
 * @param {{ singlePeriod?: boolean, labels: string[], datasets: Array<{ label?: string, data: Array }> }} model
 *   Chart.js model: labels are periods (or bar categories when singlePeriod); data items are numbers or
 *   { x, y, t } points (t = period)
 * @param {Array<{ dsIndex: number, index: number }>} points plotted points the note is marked on
 * @returns {string}
 */
export function describeNotePoints(model, points) {
  if (!points || !points.length) return '';
  const datasets = model.datasets || [];
  const labels = model.labels || [];
  const many = (count, noun, items) => (count <= NOTE_WHERE_MAX_ITEMS ? items.join(', ') : `${count} ${noun}`);

  if (model.singlePeriod) {
    const names = [];
    for (const p of points) {
      const cat = String(labels[p.index] ?? '');
      const grp = datasets.length > 1 ? String(datasets[p.dsIndex]?.label ?? '') : '';
      const name = [cat, grp].filter(Boolean).join(' · ');
      if (name && !names.includes(name)) names.push(name);
    }
    return many(names.length, 'values', names);
  }

  const periodOf = (p) => {
    const point = datasets[p.dsIndex]?.data?.[p.index];
    return point && typeof point === 'object' && point.t != null ? String(point.t) : String(labels[p.index] ?? '');
  };
  const bySeries = new Map();
  for (const p of points) {
    const t = periodOf(p);
    if (!bySeries.has(p.dsIndex)) bySeries.set(p.dsIndex, new Map());
    bySeries.get(p.dsIndex).set(labels.indexOf(t), t);
  }
  const periodText = (byPos) => {
    const sorted = [...byPos.entries()].sort((a, b) => a[0] - b[0]);
    const ranges = [];
    for (const [pos, t] of sorted) {
      const last = ranges[ranges.length - 1];
      if (last && periodsAdjacent(last.end, t, last.endPos, pos)) {
        last.end = t;
        last.endPos = pos;
      } else {
        ranges.push({ start: t, end: t, endPos: pos });
      }
    }
    if (ranges.length > NOTE_WHERE_MAX_ITEMS) {
      return `${sorted.length} periods between ${sorted[0][1]} and ${sorted[sorted.length - 1][1]}`;
    }
    return ranges.map((r) => (r.start === r.end ? r.start : `${r.start}–${r.end}`)).join(', ');
  };

  if (datasets.length <= 1) return periodText(bySeries.values().next().value);

  const parts = [...bySeries.entries()].map(([dsIndex, byPos]) => ({
    series: String(datasets[dsIndex]?.label ?? ''),
    periods: periodText(byPos),
  }));
  if (parts.every((x) => x.periods === parts[0].periods)) {
    return `${many(parts.length, 'series', parts.map((x) => x.series))}: ${parts[0].periods}`;
  }
  if (parts.length > NOTE_WHERE_MAX_ITEMS) return `${parts.length} series`;
  return parts.map((x) => `${x.series}: ${x.periods}`).join('; ');
}
