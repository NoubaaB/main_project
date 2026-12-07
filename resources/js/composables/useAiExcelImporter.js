import { ref, computed } from 'vue';
import * as XLSX from 'xlsx';
import i18n from '@/plugins/i18n';

const SUPPORTED_EXTENSIONS = ['xlsx', 'xls', 'csv', 'ods'];
const MAX_FILE_SIZE_BYTES = 15 * 1024 * 1024; // 15 MB

function translate(key, fallback) {
  try {
    const t = i18n?.global?.t;
    if (typeof t === 'function') {
      const val = t(key);
      if (val && val !== key) return val;
    }
  } catch {
    // ignore i18n fallback errors
  }
  return fallback;
}

function yieldToMainThread() {
  return new Promise((resolve) => setTimeout(resolve, 0));
}

export function formatFileSize(bytes) {
  const n = Number(bytes || 0);
  if (!Number.isFinite(n) || n <= 0) return '0 B';
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(2)} MB`;
}

export function getFileExtension(fileName = '') {
  const parts = String(fileName).toLowerCase().split('.');
  return parts.length > 1 ? parts.pop() : '';
}

export function isSupportedSpreadsheetFile(file) {
  if (!file) return false;
  const ext = getFileExtension(file.name || '');
  return SUPPORTED_EXTENSIONS.includes(ext);
}

function parseNumericCell(val) {
  if (typeof val === 'number' && Number.isFinite(val)) return val;
  if (typeof val === 'boolean' || val === null || val === undefined) return null;
  const str = String(val).trim();
  if (!str) return null;
  // Strip spaces, non-breaking spaces, currency markers, and convert comma decimals when unambiguous
  let cleaned = str.replace(/[\s\u00A0]/g, '').replace(/(dh|mad|€|\$|kg|%)$/i, '');
  if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(cleaned)) {
    cleaned = cleaned.replace(/\./g, '').replace(',', '.');
  } else if (/^-?\d+,\d+$/.test(cleaned)) {
    cleaned = cleaned.replace(',', '.');
  } else {
    cleaned = cleaned.replace(/,/g, '');
  }
  if (!/^-?\d+(\.\d+)?$/.test(cleaned)) return null;
  const num = Number(cleaned);
  return Number.isFinite(num) ? num : null;
}

function formatCellValue(val) {
  if (val instanceof Date && !Number.isNaN(val.getTime())) {
    const y = val.getFullYear();
    const m = String(val.getMonth() + 1).padStart(2, '0');
    const d = String(val.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
  }
  if (val === undefined) return null;
  if (typeof val === 'string') return val.trim();
  return val;
}

function isDateLikeValue(val) {
  if (val instanceof Date && !Number.isNaN(val.getTime())) return true;
  if (typeof val !== 'string') return false;
  const s = val.trim();
  return /^\d{4}-\d{2}-\d{2}/.test(s) || /^\d{1,2}[/-]\d{1,2}[/-]\d{2,4}$/.test(s);
}

function computeMedian(sortedNums) {
  const len = sortedNums.length;
  if (len === 0) return 0;
  const mid = Math.floor(len / 2);
  return len % 2 !== 0 ? sortedNums[mid] : (sortedNums[mid - 1] + sortedNums[mid]) / 2;
}

function sanitizeHeaders(rawHeaderRow, maxCols) {
  const used = new Set();
  const headers = [];
  for (let i = 0; i < maxCols; i++) {
    const raw = rawHeaderRow[i];
    let label = raw !== null && raw !== undefined ? String(raw).trim() : '';
    if (!label) label = `Column ${i + 1}`;
    let key = label
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/[^a-z0-9]+/g, '_')
      .replace(/^_+|_+$/g, '') || `col_${i + 1}`;

    if (used.has(key)) {
      let suffix = 2;
      while (used.has(`${key}_${suffix}`)) suffix++;
      key = `${key}_${suffix}`;
    }
    used.add(key);
    headers.push({
      key,
      label,
      title: label,
      index: i,
    });
  }
  return headers;
}

function analyzeSheetData(sheetName, rawMatrix) {
  const nonEmptyMatrix = (rawMatrix || []).filter(
    (row) => Array.isArray(row) && row.some((cell) => cell !== null && cell !== undefined && String(cell).trim() !== '')
  );

  if (nonEmptyMatrix.length === 0) {
    return {
      name: sheetName,
      headers: [],
      rows: [],
      rowCount: 0,
      columnCount: 0,
      columnStats: [],
      kpis: [],
      chart: null,
    };
  }

  const maxCols = Math.max(...nonEmptyMatrix.map((r) => r.length));
  const rawHeaderRow = nonEmptyMatrix[0];
  const headers = sanitizeHeaders(rawHeaderRow, maxCols);
  const dataRowsMatrix = nonEmptyMatrix.slice(1);

  const rows = dataRowsMatrix.map((rawRow) => {
    const obj = {};
    for (let i = 0; i < headers.length; i++) {
      obj[headers[i].key] = formatCellValue(rawRow[i] ?? null);
    }
    return obj;
  });

  const rowCount = rows.length;
  const columnStats = headers.map((h) => {
    let nonNullCount = 0;
    const numericValues = [];
    let dateCount = 0;
    let boolCount = 0;
    const freqMap = new Map();

    for (let r = 0; r < rowCount; r++) {
      const val = rows[r][h.key];
      if (val === null || val === undefined || val === '') continue;
      nonNullCount++;

      if (typeof val === 'boolean') {
        boolCount++;
      } else {
        const num = parseNumericCell(val);
        if (num !== null) {
          numericValues.push(num);
        } else if (isDateLikeValue(val)) {
          dateCount++;
        }
      }

      const strKey = String(val);
      freqMap.set(strKey, (freqMap.get(strKey) || 0) + 1);
    }

    let type = 'text';
    if (nonNullCount > 0) {
      if (numericValues.length / nonNullCount >= 0.75) {
        type = 'number';
      } else if (dateCount / nonNullCount >= 0.7) {
        type = 'date';
      } else if (boolCount / nonNullCount >= 0.8) {
        type = 'boolean';
      }
    }

    h.type = type;
    h.align = type === 'number' ? 'end' : 'start';

    const sortedNums = [...numericValues].sort((a, b) => a - b);
    const sum = sortedNums.reduce((acc, v) => acc + v, 0);
    const avg = sortedNums.length ? sum / sortedNums.length : 0;
    const min = sortedNums.length ? sortedNums[0] : 0;
    const max = sortedNums.length ? sortedNums[sortedNums.length - 1] : 0;
    const median = computeMedian(sortedNums);

    const topValues = Array.from(freqMap.entries())
      .sort((a, b) => b[1] - a[1])
      .slice(0, 6)
      .map(([value, count]) => ({ value, count }));

    return {
      key: h.key,
      label: h.label,
      type,
      nonNullCount,
      nullCount: Math.max(0, rowCount - nonNullCount),
      fillRate: rowCount > 0 ? Math.round((nonNullCount / rowCount) * 100) : 0,
      uniqueCount: freqMap.size,
      sum: type === 'number' ? Number(sum.toFixed(2)) : null,
      avg: type === 'number' ? Number(avg.toFixed(2)) : null,
      min: type === 'number' ? Number(min.toFixed(2)) : null,
      max: type === 'number' ? Number(max.toFixed(2)) : null,
      median: type === 'number' ? Number(median.toFixed(2)) : null,
      topValues,
    };
  });

  const numericCols = columnStats.filter((c) => c.type === 'number');
  const textCols = columnStats.filter((c) => c.type === 'text' || c.type === 'date');

  const kpis = [
    {
      label: translate('total_rows', 'Total Rows'),
      value: rowCount,
      icon: 'mdi-table-row',
      color: '#42A5F5',
    },
    {
      label: translate('total_columns', 'Columns'),
      value: headers.length,
      icon: 'mdi-table-column',
      color: '#1565C0',
    },
    {
      label: translate('numeric_columns', 'Numeric Metrics'),
      value: numericCols.length,
      icon: 'mdi-numeric',
      color: '#059669',
    },
  ];

  if (numericCols.length > 0) {
    const primaryNum = numericCols[0];
    kpis.push({
      label: `${primaryNum.label} (${translate('excel_sum', 'Sum')})`,
      value: primaryNum.sum,
      icon: 'mdi-sigma',
      color: '#42A5F5',
    });
  }

  // Synthesize preview chart if we have a categorical/date column and at least one numeric column
  let chart = null;
  if (numericCols.length > 0 && rowCount > 0) {
    const labelCol = textCols[0] || headers[0];
    const targetNumCols = numericCols.slice(0, 2);
    const aggregated = new Map();

    for (let i = 0; i < Math.min(rowCount, 500); i++) {
      const r = rows[i];
      const cat = String(r[labelCol.key] ?? `#${i + 1}`).slice(0, 28);
      if (!aggregated.has(cat)) {
        aggregated.set(cat, targetNumCols.map(() => 0));
      }
      const bucket = aggregated.get(cat);
      targetNumCols.forEach((nc, idx) => {
        const parsed = parseNumericCell(r[nc.key]);
        if (parsed !== null) bucket[idx] += parsed;
      });
    }

    const entries = Array.from(aggregated.entries()).slice(0, 12);
    if (entries.length > 0) {
      chart = {
        chart_type: 'bar',
        title: `${targetNumCols.map((c) => c.label).join(' & ')} — ${labelCol.label}`,
        categories: entries.map(([cat]) => cat),
        series: targetNumCols.map((nc, idx) => ({
          name: nc.label,
          data: entries.map(([, vals]) => Number(vals[idx].toFixed(2))),
        })),
        unit: /weight|kg|poids|peso/i.test(targetNumCols[0].label)
          ? 'kg'
          : (/price|amount|total|montant|dh|mad|prix|precio|tva|ttc|ht/i.test(targetNumCols[0].label) ? 'currency' : 'number'),
      };
    }
  }

  return {
    name: sheetName,
    headers,
    rows,
    rowCount,
    columnCount: headers.length,
    columnStats,
    kpis,
    chart,
  };
}

export function useAiExcelImporter() {
  const parsing = ref(false);
  const parseProgress = ref(0);
  const error = ref(null);
  const workbook = ref(null);

  const hasWorkbook = computed(() => Boolean(workbook.value && workbook.value.sheets?.length));
  const activeSheetData = computed(() => {
    if (!workbook.value?.sheets?.length) return null;
    const targetName = workbook.value.activeSheet;
    return workbook.value.sheets.find((s) => s.name === targetName) || workbook.value.sheets[0];
  });

  function clearWorkbook() {
    workbook.value = null;
    error.value = null;
    parseProgress.value = 0;
  }

  function setActiveSheet(sheetName) {
    if (!workbook.value) return;
    if (workbook.value.sheets.some((s) => s.name === sheetName)) {
      workbook.value = { ...workbook.value, activeSheet: sheetName };
    }
  }

  async function parseFile(file) {
    if (!file) return null;
    error.value = null;

    if (!isSupportedSpreadsheetFile(file)) {
      error.value = translate(
        'excel_invalid_format',
        'Invalid file format. Please upload .xlsx, .xls, .csv, or .ods'
      );
      return null;
    }

    if (file.size > MAX_FILE_SIZE_BYTES) {
      error.value = translate('excel_file_too_large', 'File too large. Maximum size is 15 MB.');
      return null;
    }

    parsing.value = true;
    parseProgress.value = 15;

    try {
      await yieldToMainThread();
      const buffer = await file.arrayBuffer();
      parseProgress.value = 40;
      await yieldToMainThread();

      const wb = XLSX.read(buffer, {
        type: 'array',
        cellDates: true,
        raw: false,
      });

      const sheetNames = wb.SheetNames || [];
      if (sheetNames.length === 0) {
        throw new Error(translate('excel_empty_error', 'The Excel file is empty or has no data rows'));
      }

      const sheets = [];
      let totalRows = 0;

      for (let i = 0; i < sheetNames.length; i++) {
        const name = sheetNames[i];
        const ws = wb.Sheets[name];
        const matrix = XLSX.utils.sheet_to_json(ws, {
          header: 1,
          defval: null,
          raw: true,
        });
        const analyzed = analyzeSheetData(name, matrix);
        sheets.push(analyzed);
        totalRows += analyzed.rowCount;
        parseProgress.value = Math.min(95, 45 + Math.round(((i + 1) / sheetNames.length) * 50));
        await yieldToMainThread();
      }

      const nonEmptySheets = sheets.filter((s) => s.rowCount > 0 || s.columnCount > 0);
      if (nonEmptySheets.length === 0 || totalRows === 0) {
        throw new Error(translate('excel_empty_error', 'The Excel file is empty or has no data rows'));
      }

      const parsedWorkbook = {
        fileName: file.name,
        fileSize: file.size,
        fileSizeFormatted: formatFileSize(file.size),
        fileExtension: getFileExtension(file.name),
        parsedAt: new Date().toISOString(),
        sheetCount: sheets.length,
        activeSheet: nonEmptySheets[0]?.name || sheets[0].name,
        totalRows,
        sheets,
      };

      workbook.value = parsedWorkbook;
      parseProgress.value = 100;
      return parsedWorkbook;
    } catch (err) {
      error.value = err?.message || translate('excel_parse_error', 'Failed to read the Excel file');
      workbook.value = null;
      return null;
    } finally {
      parsing.value = false;
    }
  }

  /**
   * Build compact structured payload for AI API (/api/ai/chat/stream & /api/ai/chat)
   */
  function buildApiPayload(options = {}) {
    if (!workbook.value) return null;
    const maxRowsPerSheet = Number(options.maxRowsPerSheet || 250);
    const includeAllRows = Boolean(options.includeAllRows);

    return {
      file_name: workbook.value.fileName,
      file_size: workbook.value.fileSize,
      file_size_formatted: workbook.value.fileSizeFormatted,
      file_extension: workbook.value.fileExtension,
      sheet_count: workbook.value.sheetCount,
      active_sheet: workbook.value.activeSheet,
      total_rows: workbook.value.totalRows,
      sheets: workbook.value.sheets.map((sheet) => {
        const limit = includeAllRows ? sheet.rows.length : maxRowsPerSheet;
        return {
          name: sheet.name,
          row_count: sheet.rowCount,
          column_count: sheet.columnCount,
          headers: sheet.headers.map((h) => ({
            key: h.key,
            label: h.label,
            type: h.type || 'text',
          })),
          column_stats: sheet.columnStats.map((st) => ({
            key: st.key,
            label: st.label,
            type: st.type,
            non_null_count: st.nonNullCount,
            fill_rate: st.fillRate,
            unique_count: st.uniqueCount,
            sum: st.sum,
            avg: st.avg,
            min: st.min,
            max: st.max,
            median: st.median,
            top_values: st.topValues,
          })),
          rows: sheet.rows.slice(0, limit),
          truncated: sheet.rows.length > limit,
        };
      }),
    };
  }

  /**
   * Metadata stored on user message (lightweight summary for conversation history)
   */
  function buildMessageExcelMeta() {
    if (!workbook.value) return null;
    const sheet = activeSheetData.value;
    return {
      file_name: workbook.value.fileName,
      file_size: workbook.value.fileSize,
      file_size_formatted: workbook.value.fileSizeFormatted,
      sheet_count: workbook.value.sheetCount,
      active_sheet: workbook.value.activeSheet,
      total_rows: workbook.value.totalRows,
      headers_preview: (sheet?.headers || []).slice(0, 8).map((h) => h.label),
    };
  }

  return {
    parsing,
    parseProgress,
    error,
    workbook,
    hasWorkbook,
    activeSheetData,
    parseFile,
    clearWorkbook,
    setActiveSheet,
    buildApiPayload,
    buildMessageExcelMeta,
    formatFileSize,
  };
}
