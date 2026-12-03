(function () {
  const grid = document.querySelector('[data-ocr-assets]');
  if (!grid) return;

  const cards = Array.from(grid.querySelectorAll('[data-payment-ocr]'));
  if (!cards.length) return;

  const assetsBase = grid.dataset.ocrAssets.replace(/\/$/, '');
  let workerPromise = null;
  let workerError = null;
  let activeCard = null;
  let processing = false;

  function setStatus(card, state, summary, progress) {
    const result = card.querySelector('[data-ocr-result]');
    if (!result) return;

    result.dataset.state = state;
    result.querySelector('[data-ocr-summary]').textContent = summary;
    result.querySelector('[data-ocr-progress]').textContent = progress || '';
  }

  function setError(card, error) {
    console.error('Analisis OCR bukti pembayaran gagal:', error);
    const message = error && error.message ? String(error.message) : String(error || '');
    setStatus(
      card,
      'error',
      'Analisis OCR gagal. Periksa koneksi dan aset OCR, lalu coba lagi.',
      ''
    );
    const progress = card.querySelector('[data-ocr-progress]');
    if (progress && message) {
      progress.textContent = 'Detail: ' + message.slice(0, 180);
    }
    const retryButton = card.querySelector('[data-ocr-retry]');
    retryButton.hidden = false;
    retryButton.disabled = processing;
  }

  function updateProgress(message) {
    if (!activeCard) return;

    const labels = {
      'loading tesseract core': 'Memuat engine OCR',
      'loading language traineddata': 'Memuat model bahasa Indonesia',
      'initializing tesseract': 'Menyiapkan engine OCR',
      'recognizing text': 'Membaca teks bukti',
    };
    const label = labels[message.status] || 'Menyiapkan OCR';
    const percentage = typeof message.progress === 'number'
      ? ' · ' + Math.round(message.progress * 100) + '%'
      : '';
    const progress = activeCard.querySelector('[data-ocr-progress]');
    if (progress) progress.textContent = label + percentage;
  }

  function getWorker() {
    if (workerError) return Promise.reject(workerError);
    if (!workerPromise) {
      const standardCorePath = assetsBase + '/tesseract-core-lstm.wasm.js';
      workerPromise = createWorker(assetsBase).catch(function (error) {
        if (!isWasmCompatibilityError(error)) throw error;
        return createWorker(standardCorePath);
      }).catch(function (error) {
        workerError = error;
        workerPromise = null;
        throw error;
      });
    }
    return workerPromise;
  }

  function isWasmCompatibilityError(error) {
    const message = error && error.message ? String(error.message) : String(error || '');
    return /wasm|webassembly|simd|compile|memory access out of bounds/i.test(message);
  }

  function createWorker(corePath) {
    return window.Tesseract.createWorker('ind', 1, {
      workerPath: assetsBase + '/worker.min.js',
      corePath: corePath,
      langPath: assetsBase + '/lang/4.0.0_best_int',
      gzip: true,
      workerBlobURL: false,
      logger: updateProgress,
      errorHandler: function (error) {
        console.error('Worker OCR mengalami kesalahan:', error);
      },
    });
  }

  function resizeImageForOcr(image) {
    const compactDevice = (window.matchMedia && window.matchMedia('(pointer: coarse)').matches)
      || (typeof navigator.deviceMemory === 'number' && navigator.deviceMemory <= 4);
    const maxDimension = compactDevice ? 1800 : 2200;
    const scale = Math.min(1, maxDimension / Math.max(image.naturalWidth, image.naturalHeight));
    if (scale === 1) return null;

    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
    canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
    const context = canvas.getContext('2d', { alpha: false });
    if (!context) throw new Error('Browser tidak dapat menyiapkan gambar untuk OCR.');
    context.drawImage(image, 0, 0, canvas.width, canvas.height);
    return canvas;
  }

  function parseAmount(rawAmount) {
    let value = rawAmount.replace(/\s+/g, '');
    if (/[.,]\d{2}$/.test(value)) value = value.slice(0, -3);
    const digits = value.replace(/\D/g, '');
    if (!digits || digits.length > 12) return null;
    return Number(digits);
  }

  function digits(value) {
    return value.replace(/\D/g, '');
  }

  function normalizeWords(value) {
    return value.toLowerCase().replace(/[^a-z0-9]/g, '');
  }

  function summarize(text, card) {
    const amounts = [];
    const amountPattern = /\b(?:RP|IDR)\s*([0-9]{1,3}(?:[.,\s][0-9]{3})*(?:[.,]\d{2})?|[0-9]{4,}(?:[.,]\d{2})?)/gi;
    text.split(/\r?\n/).forEach(function (line) {
      let match;
      while ((match = amountPattern.exec(line)) !== null) {
        const amount = parseAmount(match[1]);
        if (amount !== null && !amounts.includes(amount)) amounts.push(amount);
      }
    });

    const datePattern = /\b(?:\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4}|\d{4}[\/.-]\d{1,2}[\/.-]\d{1,2})\b/g;
    const dates = Array.from(new Set(text.match(datePattern) || []));
    const expectedAmount = Number.parseInt(card.dataset.ocrPrice, 10) || 0;
    const amountStatus = expectedAmount <= 0
      ? 'not_configured'
      : (amounts.includes(expectedAmount) ? 'match' : (amounts.length ? 'different' : 'not_found'));
    const accountNumber = digits(card.dataset.ocrAccountNumber || '');
    const accountStatus = !accountNumber
      ? 'not_configured'
      : (accountNumber.length >= 5 && digits(text).includes(accountNumber) ? 'match' : 'not_found');
    const accountName = normalizeWords(card.dataset.ocrAccountName || '');
    const accountNameStatus = !accountName
      ? 'not_configured'
      : (accountName.length >= 4 && normalizeWords(text).includes(accountName) ? 'match' : 'not_found');

    const amountSummary = {
      match: 'Nominal paket terlihat cocok.',
      different: 'Nominal yang terbaca berbeda dari harga paket.',
      not_configured: 'Harga paket belum dapat dibandingkan.',
      not_found: 'Nominal pembayaran belum terbaca dengan jelas.',
    }[amountStatus];
    const accountSummary = {
      match: 'Nomor rekening tujuan terlihat pada bukti.',
      not_configured: 'Nomor rekening tujuan belum dikonfigurasi.',
      not_found: 'Nomor rekening tujuan belum cocok terbaca.',
    }[accountStatus];

    return {
      summary: amountSummary + ' ' + accountSummary + ' Hasil OCR hanya saran; pastikan dana benar-benar masuk sebelum menyetujui.',
      expectedAmount: expectedAmount,
      amounts: amounts,
      dates: dates,
      accountStatus: accountStatus,
      accountNameStatus: accountNameStatus,
    };
  }

  function addDetail(container, label, value) {
    const detail = document.createElement('small');
    detail.textContent = label + ': ' + value;
    container.append(detail);
  }

  function formatRupiah(amount) {
    return 'Rp ' + new Intl.NumberFormat('id-ID').format(amount);
  }

  function showResult(card, text) {
    const result = summarize(text, card);
    setStatus(card, 'done', result.summary, 'Analisis selesai.');

    const details = card.querySelector('[data-ocr-details]');
    details.replaceChildren();
    addDetail(details, 'Harga paket', formatRupiah(result.expectedAmount));
    addDetail(details, 'Nominal terbaca', result.amounts.length
      ? result.amounts.map(formatRupiah).join(', ')
      : 'Belum terbaca');
    addDetail(details, 'Tanggal terbaca', result.dates.length ? result.dates.join(', ') : 'Belum terbaca');
    addDetail(details, 'Rekening tujuan', {
      match: 'terdeteksi cocok',
      not_configured: 'belum dikonfigurasi',
      not_found: 'belum cocok terbaca',
    }[result.accountStatus]);
    addDetail(details, 'Nama penerima', {
      match: 'terdeteksi',
      not_configured: 'belum dikonfigurasi',
      not_found: 'belum cocok terbaca',
    }[result.accountNameStatus]);
    details.hidden = false;
    card.querySelector('[data-ocr-retry]').hidden = true;
  }

  async function processCards(cardsToProcess) {
    if (processing || !cardsToProcess.length) return;
    processing = true;
    cardsToProcess.forEach(function (card) {
      setStatus(card, 'processing', 'Menyiapkan analisis OCR...', '');
      card.querySelector('[data-ocr-details]').hidden = true;
      card.querySelector('[data-ocr-retry]').hidden = true;
    });

    let worker;
    try {
      activeCard = cardsToProcess[0];
      worker = await getWorker();
    } catch (error) {
      cardsToProcess.forEach(function (card) { setError(card, error); });
      processing = false;
      activeCard = null;
      cardsToProcess.forEach(function (card) {
        const retryButton = card.querySelector('[data-ocr-retry]');
        if (!retryButton.hidden) retryButton.disabled = false;
      });
      return;
    }

    for (const card of cardsToProcess) {
      activeCard = card;
      const image = card.querySelector('[data-ocr-image]');
      setStatus(card, 'processing', 'Menganalisis bukti pembayaran...', 'Menunggu OCR');
      let resizedImage = null;
      try {
        if (!image || !image.src) throw new Error('Gambar bukti tidak tersedia.');
        await image.decode();
        if (!image.naturalWidth || !image.naturalHeight) throw new Error('Gambar bukti tidak dapat dibaca.');
        resizedImage = resizeImageForOcr(image);
        const response = await worker.recognize(resizedImage || image);
        showResult(card, response.data.text || '');
      } catch (error) {
        setError(card, error);
      } finally {
        if (resizedImage) {
          resizedImage.width = 0;
          resizedImage.height = 0;
        }
      }
    }

    activeCard = null;
    processing = false;
    cards.forEach(function (card) {
      const retryButton = card.querySelector('[data-ocr-retry]');
      if (!retryButton.hidden) retryButton.disabled = false;
    });
  }

  cards.forEach(function (card) {
    setStatus(card, 'queued', 'Menunggu giliran analisis...', '');
    const retryButton = card.querySelector('[data-ocr-retry]');
    retryButton.addEventListener('click', function () {
      if (processing) return;
      workerError = null;
      workerPromise = null;
      processCards([card]);
    });
  });

  if (!window.Tesseract || typeof window.Tesseract.createWorker !== 'function') {
    cards.forEach(function (card) {
      setError(card, new Error('Pustaka OCR tidak termuat.'));
    });
    return;
  }

  processCards(cards);
})();
