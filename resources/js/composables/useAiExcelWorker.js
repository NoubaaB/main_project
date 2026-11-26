import { ref } from 'vue';
import * as XLSX from 'xlsx';

const MAX_FILE_SIZE_BYTES = 10 * 1024 * 1024; // 10 MB
const ALLOWED_EXTENSIONS = ['.xlsx', '.xls', '.csv'];

/**
 * Pure statistical computation routine.
 * Serialized into an inline Blob Web Worker so large spreadsheets compute off the main thread,
 * and reused directly as a graceful fallback if Blob Workers are blocked by CSP.
 */
function computeSheetStatistics(payload) {
  const { headers, rows, filename, sheetName, sheetNames, totalSheetCount, fiscalContext } = payload;
  const activeCity = String(fiscalContext?.company_city || 'Dakhla');
  const activeAppliesTva = fiscalContext?.applies_tva !== undefined ? Boolean(fiscalContext.applies_tva) : false;
  const activeTvaRate = activeAppliesTva ? Number(fiscalContext?.default_tva_rate ?? 20) : 0;
  const activeFiscalBadge = String(
    fiscalContext?.badge_label || (activeAppliesTva ? `${activeCity} · TVA ${activeTvaRate}%` : `${activeCity} · 0% TVA`)
  );

  const round2 = (num) => {
    if (!Number.isFinite(num)) return 0;
    return Math.round((num + Number.EPSILON) * 100) / 100;
  };

  const toNumber = (val) => {
    if (typeof val === 'number') return Number.isFinite(val) ? val : null;
    if (typeof val !== 'string') return null;
    const trimmed = val.trim();
    if (!trimmed) return null;
    // Strip currency labels & spaces, normalize comma decimal if needed
    const stripped = trimmed
      .replace(/\s+(dh|mad|eur|usd|kg|t)$/i, '')
      .replace(/[\u00A0\s]/g, '');
    // Handle French format like 1234,56 vs 1,234.56
    let normalized = stripped;
    if (/^-?\d{1,3}(\.\d{3})*,\d+$/.test(stripped)) {
      normalized = stripped.replace(/\./g, '').replace(',', '.');
    } else if (/^-?\d+,\d{1,4}$/.test(stripped)) {
      normalized = stripped.replace(',', '.');
    } else {
      normalized = stripped.replace(/,/g, '');
    }
    if (!/^-?\d+(\.\d+)?$/.test(normalized)) return null;
    const parsed = Number(normalized);
    return Number.isFinite(parsed) ? parsed : null;
  };

  const isDateLike = (val) => {
    if (val instanceof Date && !isNaN(val.getTime())) return true;
    if (typeof val !== 'string') return false;
    return /^\d{4}-\d{2}-\d{2}/.test(val.trim()) || /^\d{2}\/\d{2}\/\d{4}$/.test(val.trim());
  };

  const rowCount = rows.length;
  const columnCount = headers.length;

  const columns = headers.map((colName) => {
    const rawVals = rows.map((r) => r[colName]);
    const nonNullVals = rawVals.filter((v) => v !== null && v !== undefined && String(v).trim() !== '');
    const nonNullCount = nonNullVals.length;
    const nullCount = rowCount - nonNullCount;
    const fillRate = rowCount > 0 ? round2((nonNullCount / rowCount) * 100) : 0;

    const numericVals = [];
    let dateCount = 0;
    const freqMap = Object.create(null);

    for (let i = 0; i < nonNullVals.length; i++) {
      const val = nonNullVals[i];
      const num = toNumber(val);
      if (num !== null) {
        numericVals.push(num);
      } else if (isDateLike(val)) {
        dateCount++;
      }
      const key = String(val).trim();
      freqMap[key] = (freqMap[key] || 0) + 1;
    }

    const numericRatio = nonNullCount > 0 ? numericVals.length / nonNullCount : 0;
    const dateRatio = nonNullCount > 0 ? dateCount / nonNullCount : 0;

    let type = 'categorical';
    if (nonNullCount === 0) {
      type = 'empty';
    } else if (numericRatio >= 0.75) {
      type = 'numeric';
    } else if (dateRatio >= 0.75) {
      type = 'date';
    }

    const lowerName = String(colName).toLowerCase();
    const isCurrencyLike = /(price|prix|montant|total|amount|dh|mad|cout|cost|solde|balance|paiement|payment|facture|invoice|ht|net|ttc|tva|payroll|salaire)/i.test(lowerName) && !/(weight|poids|kg|qty|quantit|nbr|count|box)/i.test(lowerName);
    const isWeightLike = /(weight|poids|kg|tonnage|frais|congele|guano)/i.test(lowerName);

    const colStats = {
      name: colName,
      type,
      totalCount: rowCount,
      nonNullCount,
      nullCount,
      fillRate,
      uniqueCount: Object.keys(freqMap).length,
      isCurrencyLike,
      isWeightLike,
      sum: null,
      avg: null,
      min: null,
      max: null,
      median: null,
      zeroCount: 0,
      negativeCount: 0,
      distribution: [],
      topValues: [],
    };

    if (type === 'numeric' && numericVals.length > 0) {
      const sorted = numericVals.slice().sort((a, b) => a - b);
      let sum = 0;
      let zeroCount = 0;
      let negativeCount = 0;
      for (let i = 0; i < sorted.length; i++) {
        sum += sorted[i];
        if (sorted[i] === 0) zeroCount++;
        if (sorted[i] < 0) negativeCount++;
      }
      const min = sorted[0];
      const max = sorted[sorted.length - 1];
      const avg = sum / sorted.length;
      const mid = Math.floor(sorted.length / 2);
      const median = sorted.length % 2 !== 0 ? sorted[mid] : (sorted[mid - 1] + sorted[mid]) / 2;

      colStats.sum = round2(sum);
      colStats.avg = round2(avg);
      colStats.min = round2(min);
      colStats.max = round2(max);
      colStats.median = round2(median);
      colStats.zeroCount = zeroCount;
      colStats.negativeCount = negativeCount;

      // 5 equal-interval histogram buckets
      if (max > min) {
        const bucketCount = 5;
        const step = (max - min) / bucketCount;
        const buckets = [];
        for (let b = 0; b < bucketCount; b++) {
          const bStart = min + b * step;
          const bEnd = b === bucketCount - 1 ? max : min + (b + 1) * step;
          buckets.push({
            label: `${round2(bStart)} - ${round2(bEnd)}`,
            min: round2(bStart),
            max: round2(bEnd),
            count: 0,
            percentage: 0,
          });
        }
        for (let i = 0; i < sorted.length; i++) {
          const val = sorted[i];
          let idx = Math.floor((val - min) / step);
          if (idx >= bucketCount) idx = bucketCount - 1;
          if (idx < 0) idx = 0;
          buckets[idx].count++;
        }
        for (let b = 0; b < buckets.length; b++) {
          buckets[b].percentage = round2((buckets[b].count / sorted.length) * 100);
        }
        colStats.distribution = buckets;
      } else {
        colStats.distribution = [{
          label: `${round2(min)}`,
          min: round2(min),
          max: round2(max),
          count: sorted.length,
          percentage: 100,
        }];
      }
    } else {
      const entries = Object.entries(freqMap)
        .sort((a, b) => b[1] - a[1])
        .slice(0, 6)
        .map(([value, count]) => ({
          value,
          count,
          percentage: nonNullCount > 0 ? round2((count / nonNullCount) * 100) : 0,
        }));
      colStats.topValues = entries;
    }

    return colStats;
  });

  const numericColumns = columns.filter((c) => c.type === 'numeric');
  const categoricalColumns = columns.filter((c) => c.type !== 'numeric');

  // Detect Moroccan / Dakhla accounting cues
  const joinedHeaders = headers.join(' ').toLowerCase() + ' ' + String(filename || '').toLowerCase();
  const hasTvaColumn = /\b(tva|tax|vat|ttc)\b/i.test(joinedHeaders);
  const accountingKeywords = [
    'charge', 'facture', 'invoice', 'fournisseur', 'supplier', 'client',
    'paiement', 'payment', 'reglement', 'dh', 'mad', 'ht', 'net', 'dakhla',
    'stock', 'poids', 'weight', 'production', 'shipping', 'payroll', 'salaire',
  ].filter((kw) => joinedHeaders.includes(kw));

  const primaryCurrencyCol = numericColumns.find((c) => c.isCurrencyLike) || numericColumns[0] || null;
  const primaryCategoryCol = categoricalColumns.find((c) => c.uniqueCount > 1 && c.uniqueCount <= 30) || categoricalColumns[0] || null;

  // Build quick aggregate chart preview if both category and numeric exist (or numeric distribution)
  let suggestedChart = null;
  if (primaryNumericForChart(numericColumns) && primaryCategoryCol) {
    const numCol = primaryNumericForChart(numericColumns);
    const agg = Object.create(null);
    for (let i = 0; i < rows.length; i++) {
      const catRaw = rows[i][primaryCategoryCol.name];
      const cat = catRaw !== null && catRaw !== undefined && String(catRaw).trim() !== '' ? String(catRaw).trim() : 'N/A';
      const val = toNumber(rows[i][numCol.name]);
      if (val !== null) {
        agg[cat] = (agg[cat] || 0) + val;
      }
    }
    const topCategories = Object.entries(agg)
      .sort((a, b) => b[1] - a[1])
      .slice(0, 12);

    if (topCategories.length > 0) {
      suggestedChart = {
        title: `${numCol.name} — ${primaryCategoryCol.name}`,
        type: topCategories.length <= 6 ? 'donut' : 'bar',
        currency: numCol.isCurrencyLike ? 'DH' : null,
        value_format: numCol.isCurrencyLike ? 'currency' : (numCol.isWeightLike ? 'weight' : 'number'),
        unit: numCol.isCurrencyLike ? 'DH' : (numCol.isWeightLike ? 'Kg' : ''),
        company_city: activeCity,
        applies_tva: activeAppliesTva,
        default_tva_rate: activeTvaRate,
        fiscal_badge: activeFiscalBadge,
        zero_tva: !activeAppliesTva,
        dakhla_zero_tva: !activeAppliesTva,
        categories: topCategories.map(([k]) => k),
        series: [{ name: numCol.name, data: topCategories.map(([, v]) => round2(v)) }],
        kpis: [
          { label: numCol.name, value: numCol.sum, suffix: numCol.isCurrencyLike ? 'DH' : (numCol.isWeightLike ? 'Kg' : ''), icon: numCol.isCurrencyLike ? 'mdi-cash-multiple' : 'mdi-sigma', color: '#42A5F5' },
          { label: 'Avg', value: numCol.avg, suffix: numCol.isCurrencyLike ? 'DH' : '', icon: 'mdi-chart-line', color: '#1565C0' },
          { label: 'Max', value: numCol.max, suffix: numCol.isCurrencyLike ? 'DH' : '', icon: 'mdi-arrow-up-bold-circle-outline', color: '#059669' },
          { label: 'Rows', value: rowCount, suffix: '', icon: 'mdi-table-row', color: '#0284C7' },
        ],
      };
    }
  } else if (primaryCurrencyCol && primaryCurrencyCol.distribution.length > 0) {
    suggestedChart = {
      title: `${primaryCurrencyCol.name} Distribution`,
      type: 'bar',
      currency: primaryCurrencyCol.isCurrencyLike ? 'DH' : null,
      value_format: primaryCurrencyCol.isCurrencyLike ? 'currency' : 'number',
      unit: primaryCurrencyCol.isCurrencyLike ? 'DH' : '',
      company_city: activeCity,
      applies_tva: activeAppliesTva,
      default_tva_rate: activeTvaRate,
      fiscal_badge: activeFiscalBadge,
      zero_tva: !activeAppliesTva,
      dakhla_zero_tva: !activeAppliesTva,
      categories: primaryCurrencyCol.distribution.map((d) => d.label),
      series: [{ name: primaryCurrencyCol.name, data: primaryCurrencyCol.distribution.map((d) => d.count) }],
      kpis: [
        { label: primaryCurrencyCol.name, value: primaryCurrencyCol.sum, suffix: primaryCurrencyCol.isCurrencyLike ? 'DH' : '', icon: 'mdi-cash-multiple', color: '#42A5F5' },
        { label: 'Avg', value: primaryCurrencyCol.avg, suffix: primaryCurrencyCol.isCurrencyLike ? 'DH' : '', icon: 'mdi-chart-line', color: '#1565C0' },
        { label: 'Median', value: primaryCurrencyCol.median, suffix: primaryCurrencyCol.isCurrencyLike ? 'DH' : '', icon: 'mdi-align-vertical-center', color: '#059669' },
        { label: 'Rows', value: rowCount, suffix: '', icon: 'mdi-table-row', color: '#0284C7' },
      ],
    };
  }

  function primaryNumericForChart(numCols) {
    return numCols.find((c) => c.isCurrencyLike) || numCols.find((c) => c.isWeightLike) || numCols[0] || null;
  }

  const regimeNote = activeAppliesTva
    ? `Company Fiscal Note (${activeCity}): ${hasTvaColumn ? `TVA/TTC column detected — verify ${activeTvaRate}% standard Moroccan TVA on local transactions (0% Export).` : `Standard ${activeTvaRate}% Moroccan TVA applies to domestic amounts in ${activeCity}.`}`
    : `${activeCity} Fiscal Note: ${hasTvaColumn ? `TVA/TTC column detected in workbook — ${activeCity} operates at 0% TVA (HT = Net).` : `No TVA column detected (${activeCity} 0% TVA HT = Net applies).`}`;

  const lines = [
    `File: ${filename} (Sheet: ${sheetName}, ${totalSheetCount} sheet(s))`,
    `Dimensions: ${rowCount} rows x ${columnCount} columns (${numericColumns.length} numeric, ${categoricalColumns.length} categorical)`,
    regimeNote,
  ];
  for (const col of columns.slice(0, 15)) {
    if (col.type === 'numeric') {
      lines.push(`- ${col.name} [numeric, fill ${col.fillRate}%]: sum=${col.sum}, avg=${col.avg}, min=${col.min}, max=${col.max}, median=${col.median}`);
    } else {
      const top = col.topValues.slice(0, 3).map((t) => `${t.value} (${t.count})`).join(', ');
      lines.push(`- ${col.name} [${col.type}, fill ${col.fillRate}%, unique=${col.uniqueCount}]: top=[${top}]`);
    }
  }

  return {
    filename,
    sheetName,
    sheets: sheetNames,
    totalSheetCount,
    rowCount,
    columnCount,
    numericCount: numericColumns.length,
    categoricalCount: categoricalColumns.length,
    columns,
    statistics: {
      totalRows: rowCount,
      totalColumns: columnCount,
      numericColumns: numericColumns.length,
      categoricalColumns: categoricalColumns.length,
      overallFillRate: columns.length
        ? round2(columns.reduce((acc, c) => acc + c.fillRate, 0) / columns.length)
        : 0,
    },
    accountingCues: {
      detectedCurrency: primaryCurrencyCol?.isCurrencyLike ? 'DH' : null,
      hasTvaColumn,
      company_city: activeCity,
      applies_tva: activeAppliesTva,
      tva_rate: activeTvaRate,
      dakhlaZeroTva: !activeAppliesTva,
      keywords: accountingKeywords,
    },
    suggestedChart,
    summaryText: lines.join('\n'),
    sampleRows: rows.slice(0, 50),
    previewRows: rows.slice(0, 200),
  };
}

function runStatsInWorker(payload) {
  if (typeof Worker === 'undefined' || typeof Blob === 'undefined' || typeof URL === 'undefined') {
    return Promise.resolve(computeSheetStatistics(payload));
  }

  return new Promise((resolve) => {
    let workerUrl = null;
    let worker = null;
    let settled = false;

    const finish = (result) => {
      if (settled) return;
      settled = true;
      if (worker) {
        try { worker.terminate(); } catch (_) {}
      }
      if (workerUrl) {
        try { URL.revokeObjectURL(workerUrl); } catch (_) {}
      }
      resolve(result);
    };

    try {
      const source = `
        const computeSheetStatistics = ${computeSheetStatistics.toString()};
        self.onmessage = function (e) {
          try {
            const result = computeSheetStatistics(e.data);
            self.postMessage({ ok: true, result });
          } catch (err) {
            self.postMessage({ ok: false, error: err && err.message ? err.message : 'Worker computation failed' });
          }
        };
      `;
      const blob = new Blob([source], { type: 'application/javascript' });
      workerUrl = URL.createObjectURL(blob);
      worker = new Worker(workerUrl);

      worker.onmessage = (e) => {
        if (e.data && e.data.ok) {
          finish(e.data.result);
        } else {
          // Fallback to main thread on unexpected worker error
          finish(computeSheetStatistics(payload));
        }
      };

      worker.onerror = () => {
        finish(computeSheetStatistics(payload));
      };

      worker.postMessage(payload);
    } catch (_) {
      finish(computeSheetStatistics(payload));
    }
  });
}

function normalizeCellValue(val) {
  if (val === null || val === undefined) return null;
  if (val instanceof Date && !isNaN(val.getTime())) {
    const y = val.getFullYear();
    const m = String(val.getMonth() + 1).padStart(2, '0');
    const d = String(val.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
  }
  if (typeof val === 'number') {
    return Number.isFinite(val) ? Math.round((val + Number.EPSILON) * 10000) / 10000 : null;
  }
  if (typeof val === 'boolean') return val ? 'true' : 'false';
  return String(val).trim();
}

export function useAiExcelWorker() {
  const isParsing = ref(false);
  const parseError = ref(null);
  const excelData = ref(null);

  const validateFile = (file) => {
    if (!file) return 'excel_parse_error';
    const name = String(file.name || '').toLowerCase();
    const hasValidExt = ALLOWED_EXTENSIONS.some((ext) => name.endsWith(ext));
    if (!hasValidExt) return 'excel_invalid_format';
    if (file.size > MAX_FILE_SIZE_BYTES) return 'excel_file_too_large';
    return null;
  };

  const parseSheetFromWorkbook = async (workbook, filename, targetSheetName = null, fiscalContext = null) => {
    const sheetNames = workbook.SheetNames || [];
    if (sheetNames.length === 0) {
      throw new Error('excel_empty_error');
    }

    const sheetName = targetSheetName && sheetNames.includes(targetSheetName) ? targetSheetName : sheetNames[0];
    const worksheet = workbook.Sheets[sheetName];
    const matrix = XLSX.utils.sheet_to_json(worksheet, {
      header: 1,
      defval: null,
      raw: true,
    });

    // Drop completely empty leading/trailing rows
    const nonEmptyMatrix = matrix.filter((row) =>
      Array.isArray(row) && row.some((cell) => cell !== null && cell !== undefined && String(cell).trim() !== '')
    );

    if (nonEmptyMatrix.length < 2) {
      throw new Error('excel_empty_error');
    }

    const rawHeaders = nonEmptyMatrix[0];
    const seenHeaders = new Set();
    const headers = rawHeaders.map((h, idx) => {
      let base = h !== null && h !== undefined && String(h).trim() !== '' ? String(h).trim() : `Column_${idx + 1}`;
      let unique = base;
      let suffix = 2;
      while (seenHeaders.has(unique)) {
        unique = `${base}_${suffix++}`;
      }
      seenHeaders.add(unique);
      return unique;
    });

    const rows = [];
    for (let r = 1; r < nonEmptyMatrix.length; r++) {
      const rawRow = nonEmptyMatrix[r];
      const obj = {};
      let hasData = false;
      for (let c = 0; c < headers.length; c++) {
        const val = normalizeCellValue(rawRow[c]);
        obj[headers[c]] = val;
        if (val !== null && val !== '') hasData = true;
      }
      if (hasData) rows.push(obj);
    }

    if (rows.length === 0) {
      throw new Error('excel_empty_error');
    }

    const computed = await runStatsInWorker({
      headers,
      rows,
      filename,
      sheetName,
      sheetNames,
      totalSheetCount: sheetNames.length,
      fiscalContext,
    });

    return computed;
  };

  let cachedWorkbook = null;
  let cachedFilename = '';
  let cachedFiscalContext = null;

  const parseExcelFile = async (file, fiscalContext = null) => {
    parseError.value = null;
    const validationKey = validateFile(file);
    if (validationKey) {
      parseError.value = validationKey;
      return { ok: false, errorKey: validationKey };
    }

    isParsing.value = true;
    try {
      const buffer = await file.arrayBuffer();
      const workbook = XLSX.read(new Uint8Array(buffer), {
        type: 'array',
        cellDates: true,
      });
      cachedWorkbook = workbook;
      cachedFilename = file.name;
      cachedFiscalContext = fiscalContext ? { ...fiscalContext } : null;

      const parsed = await parseSheetFromWorkbook(workbook, file.name, null, cachedFiscalContext);
      excelData.value = parsed;
      return { ok: true, data: parsed };
    } catch (err) {
      const key = err && ['excel_empty_error', 'excel_invalid_format', 'excel_file_too_large'].includes(err.message)
        ? err.message
        : 'excel_parse_error';
      parseError.value = key;
      return { ok: false, errorKey: key };
    } finally {
      isParsing.value = false;
    }
  };

  const switchExcelSheet = async (sheetName, fiscalContext = null) => {
    if (!cachedWorkbook || !sheetName) return null;
    if (fiscalContext) cachedFiscalContext = { ...fiscalContext };
    isParsing.value = true;
    try {
      const parsed = await parseSheetFromWorkbook(cachedWorkbook, cachedFilename, sheetName, cachedFiscalContext);
      excelData.value = parsed;
      return parsed;
    } catch (err) {
      parseError.value = 'excel_parse_error';
      return null;
    } finally {
      isParsing.value = false;
    }
  };

  const clearExcel = () => {
    excelData.value = null;
    parseError.value = null;
    cachedWorkbook = null;
    cachedFilename = '';
  };

  const setExcelData = (data) => {
    excelData.value = data || null;
  };

  return {
    isParsing,
    parseError,
    excelData,
    parseExcelFile,
    switchExcelSheet,
    clearExcel,
    setExcelData,
  };
}

export default useAiExcelWorker;
