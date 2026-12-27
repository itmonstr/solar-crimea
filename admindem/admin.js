(() => {
  const MAX_SIZE = 5 * 1024 * 1024;
  const ALLOWED = ['image/jpeg', 'image/png', 'image/webp'];
  const CROP_OUTPUT = 1080;
  const CROP_BOX = 260;

  const formatSize = bytes => {
    if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} МБ`;
    return `${Math.max(1, Math.round(bytes / 1024))} КБ`;
  };

  const validateFile = file => {
    if (!ALLOWED.includes(file.type)) {
      return `Файл «${file.name}» пропущен — поддерживаются только JPG, PNG и WebP.`;
    }
    if (file.size > MAX_SIZE) {
      return `Файл «${file.name}» больше 5 МБ (${formatSize(file.size)}) и пропущен.`;
    }
    return '';
  };

  const wireDropzone = (zone, onFiles) => {
    const activate = e => {
      e.preventDefault();
      zone.classList.add('is-dragover');
    };
    const deactivate = () => zone.classList.remove('is-dragover');
    ['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, activate));
    ['dragleave', 'drop'].forEach(ev => zone.addEventListener(ev, deactivate));
    zone.addEventListener('drop', e => {
      e.preventDefault();
      if (e.dataTransfer?.files?.length) onFiles([...e.dataTransfer.files]);
    });
  };

  const initMainPhoto = () => {
    const zone = document.getElementById('mainPhotoZone');
    const input = document.getElementById('mainPhotoInput');
    const preview = document.getElementById('mainPhotoPreview');
    const errorBox = document.getElementById('mainPhotoError');
    const removeCurrent = document.getElementById('removeMainPhoto');
    const currentBox = document.getElementById('currentMainPhotoBox');
    const form = input?.closest('form');
    if (!zone || !input || !preview) return;

    let objectUrl = null;
    let originalFile = null;
    let loadedImg = null;
    let mode = 'crop'; // 'crop' | 'original'
    let zoom = 1;
    let offsetX = 0;
    let offsetY = 0;
    let renderToken = 0;
    let cropPromise = null;

    const setInputFile = file => {
      const dt = new DataTransfer();
      if (file) dt.items.add(file);
      input.files = dt.files;
    };

    const clampOffsets = () => {
      if (!loadedImg) return;
      const baseScale = Math.max(CROP_BOX / loadedImg.naturalWidth, CROP_BOX / loadedImg.naturalHeight);
      const displayW = loadedImg.naturalWidth * baseScale * zoom;
      const displayH = loadedImg.naturalHeight * baseScale * zoom;
      const maxX = Math.max(0, (displayW - CROP_BOX) / 2);
      const maxY = Math.max(0, (displayH - CROP_BOX) / 2);
      offsetX = Math.max(-maxX, Math.min(maxX, offsetX));
      offsetY = Math.max(-maxY, Math.min(maxY, offsetY));
    };

    const exportCroppedFile = () => {
      if (!originalFile || !loadedImg) return Promise.resolve();
      if (mode === 'original') {
        setInputFile(originalFile);
        return Promise.resolve();
      }
      const token = ++renderToken;
      clampOffsets();
      const canvas = document.createElement('canvas');
      canvas.width = CROP_OUTPUT;
      canvas.height = CROP_OUTPUT;
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, CROP_OUTPUT, CROP_OUTPUT);

      const baseScale = Math.max(CROP_BOX / loadedImg.naturalWidth, CROP_BOX / loadedImg.naturalHeight);
      const scale = baseScale * zoom;
      const factor = CROP_OUTPUT / CROP_BOX;
      const drawW = loadedImg.naturalWidth * scale * factor;
      const drawH = loadedImg.naturalHeight * scale * factor;
      const drawX = (CROP_OUTPUT - drawW) / 2 + offsetX * factor;
      const drawY = (CROP_OUTPUT - drawH) / 2 + offsetY * factor;
      ctx.drawImage(loadedImg, drawX, drawY, drawW, drawH);

      const outType = originalFile.type === 'image/png' ? 'image/png' : 'image/jpeg';
      const outExt = outType === 'image/png' ? '.png' : '.jpg';
      const baseName = originalFile.name.replace(/\.[^.]+$/, '');

      cropPromise = new Promise(resolve => {
        canvas.toBlob(blob => {
          if (token === renderToken && blob) {
            const cropped = new File([blob], `${baseName}-1x1${outExt}`, {
              type: outType,
              lastModified: Date.now(),
            });
            setInputFile(cropped);
            const infoEl = preview.querySelector('.cropper-size-info');
            if (infoEl) {
              infoEl.textContent = `Будет сохранено: ${CROP_OUTPUT}×${CROP_OUTPUT} px · ${formatSize(cropped.size)}`;
            }
          }
          resolve();
        }, outType, 0.88);
      });
      return cropPromise;
    };

    const render = () => {
      preview.replaceChildren();
      if (!originalFile || !loadedImg || !objectUrl) {
        preview.hidden = true;
        return;
      }
      preview.hidden = false;

      const wrap = document.createElement('div');
      wrap.className = 'cropper-card';

      const topBar = document.createElement('div');
      topBar.className = 'cropper-top';
      const modeSwitch = document.createElement('div');
      modeSwitch.className = 'cropper-modes';
      const btnCrop = document.createElement('button');
      btnCrop.type = 'button';
      btnCrop.className = mode === 'crop' ? 'cropper-mode is-active' : 'cropper-mode';
      btnCrop.textContent = 'Обрезать 1:1 (1080×1080)';
      const btnOrig = document.createElement('button');
      btnOrig.type = 'button';
      btnOrig.className = mode === 'original' ? 'cropper-mode is-active' : 'cropper-mode';
      btnOrig.textContent = 'Без обрезки (оригинал)';
      modeSwitch.append(btnCrop, btnOrig);

      const clearBtn = document.createElement('button');
      clearBtn.type = 'button';
      clearBtn.className = 'secondary compact-btn';
      clearBtn.textContent = 'Убрать';
      clearBtn.addEventListener('click', () => {
        if (objectUrl) {
          URL.revokeObjectURL(objectUrl);
          objectUrl = null;
        }
        originalFile = null;
        loadedImg = null;
        input.value = '';
        if (errorBox) {
          errorBox.hidden = true;
          errorBox.textContent = '';
        }
        render();
      });
      topBar.append(modeSwitch, clearBtn);

      const body = document.createElement('div');
      body.className = 'cropper-body';

      const stage = document.createElement('div');
      stage.className = mode === 'crop' ? 'cropper-stage is-crop' : 'cropper-stage is-original';
      const imgEl = document.createElement('img');
      imgEl.src = objectUrl;
      imgEl.alt = originalFile.name;
      imgEl.draggable = false;
      stage.appendChild(imgEl);
      if (mode === 'crop') {
        const grid = document.createElement('div');
        grid.className = 'cropper-grid';
        grid.setAttribute('aria-hidden', 'true');
        stage.appendChild(grid);
      }

      const controls = document.createElement('div');
      controls.className = 'cropper-controls';
      const titleEl = document.createElement('strong');
      titleEl.textContent = originalFile.name;
      const origInfo = document.createElement('span');
      origInfo.className = 'cropper-orig-info';
      origInfo.textContent = `Исходник: ${loadedImg.naturalWidth}×${loadedImg.naturalHeight} px · ${formatSize(originalFile.size)}`;
      const sizeInfo = document.createElement('span');
      sizeInfo.className = 'cropper-size-info';
      sizeInfo.textContent = mode === 'crop'
        ? `Будет сохранено: ${CROP_OUTPUT}×${CROP_OUTPUT} px`
        : `Будет сохранён оригинал · ${formatSize(originalFile.size)}`;
      controls.append(titleEl, origInfo, sizeInfo);

      const applyTransform = () => {
        if (mode !== 'crop') {
          imgEl.style.width = '';
          imgEl.style.height = '';
          imgEl.style.transform = '';
          return;
        }
        clampOffsets();
        const baseScale = Math.max(CROP_BOX / loadedImg.naturalWidth, CROP_BOX / loadedImg.naturalHeight);
        const w = loadedImg.naturalWidth * baseScale * zoom;
        const h = loadedImg.naturalHeight * baseScale * zoom;
        imgEl.style.width = `${w}px`;
        imgEl.style.height = `${h}px`;
        imgEl.style.transform = `translate(${offsetX}px, ${offsetY}px)`;
      };

      if (mode === 'crop') {
        const hint = document.createElement('p');
        hint.className = 'cropper-hint';
        hint.textContent = 'Перетащите фото внутри квадрата мышкой или пальцем и при необходимости приблизьте ползунком.';
        const zoomLabel = document.createElement('label');
        zoomLabel.className = 'cropper-zoom';
        const zoomText = document.createElement('span');
        zoomText.textContent = `Масштаб: ${Math.round(zoom * 100)}%`;
        const slider = document.createElement('input');
        slider.type = 'range';
        slider.min = '1';
        slider.max = '2.5';
        slider.step = '0.02';
        slider.value = String(zoom);
        slider.addEventListener('input', () => {
          zoom = parseFloat(slider.value) || 1;
          zoomText.textContent = `Масштаб: ${Math.round(zoom * 100)}%`;
          applyTransform();
        });
        slider.addEventListener('change', () => exportCroppedFile());
        zoomLabel.append(zoomText, slider);

        const resetBtn = document.createElement('button');
        resetBtn.type = 'button';
        resetBtn.className = 'secondary compact-btn';
        resetBtn.textContent = 'Сбросить рамку';
        resetBtn.addEventListener('click', () => {
          zoom = 1;
          offsetX = 0;
          offsetY = 0;
          slider.value = '1';
          zoomText.textContent = 'Масштаб: 100%';
          applyTransform();
          exportCroppedFile();
        });
        controls.append(hint, zoomLabel, resetBtn);

        let dragging = false;
        let startX = 0;
        let startY = 0;
        let baseX = 0;
        let baseY = 0;
        stage.addEventListener('pointerdown', e => {
          dragging = true;
          startX = e.clientX;
          startY = e.clientY;
          baseX = offsetX;
          baseY = offsetY;
          stage.setPointerCapture(e.pointerId);
          stage.classList.add('is-dragging');
        });
        stage.addEventListener('pointermove', e => {
          if (!dragging) return;
          offsetX = baseX + (e.clientX - startX);
          offsetY = baseY + (e.clientY - startY);
          applyTransform();
        });
        const endDrag = () => {
          if (!dragging) return;
          dragging = false;
          stage.classList.remove('is-dragging');
          exportCroppedFile();
        };
        stage.addEventListener('pointerup', endDrag);
        stage.addEventListener('pointercancel', endDrag);
      } else {
        const hint = document.createElement('p');
        hint.className = 'cropper-hint';
        hint.textContent = 'Фото загрузится целиком без обрезки. Подходит для студийных PNG на белом фоне.';
        controls.append(hint);
      }

      btnCrop.addEventListener('click', () => {
        mode = 'crop';
        render();
      });
      btnOrig.addEventListener('click', () => {
        mode = 'original';
        render();
      });

      body.append(stage, controls);
      wrap.append(topBar, body);
      preview.appendChild(wrap);
      applyTransform();
      exportCroppedFile();
    };

    const setFile = files => {
      if (errorBox) {
        errorBox.hidden = true;
        errorBox.textContent = '';
      }
      const file = files[0];
      if (!file) {
        if (originalFile) exportCroppedFile();
        return;
      }
      const err = validateFile(file);
      if (err) {
        if (errorBox) {
          errorBox.textContent = err;
          errorBox.hidden = false;
        }
        if (originalFile) exportCroppedFile();
        return;
      }
      if (objectUrl) URL.revokeObjectURL(objectUrl);
      objectUrl = URL.createObjectURL(file);
      const img = new Image();
      img.onload = () => {
        originalFile = file;
        loadedImg = img;
        zoom = 1;
        offsetX = 0;
        offsetY = 0;
        const ratio = img.naturalWidth / Math.max(1, img.naturalHeight);
        // Automatically enable 1:1 crop for non-square photos (16:9, 9:16, 4:3, 3:4)
        mode = (ratio > 1.15 || ratio < 0.87) ? 'crop' : 'original';
        if (removeCurrent) {
          removeCurrent.checked = false;
          currentBox?.classList.remove('is-removing');
        }
        render();
      };
      img.onerror = () => {
        if (errorBox) {
          errorBox.textContent = 'Не удалось прочитать изображение. Проверьте файл.';
          errorBox.hidden = false;
        }
      };
      img.src = objectUrl;
    };

    input.addEventListener('change', () => setFile([...(input.files || [])]));
    wireDropzone(zone, setFile);

    removeCurrent?.addEventListener('change', () => {
      currentBox?.classList.toggle('is-removing', removeCurrent.checked);
    });

    if (form) {
      form.addEventListener('submit', e => {
        if (originalFile && mode === 'crop' && cropPromise) {
          e.preventDefault();
          const submitter = e.submitter;
          exportCroppedFile().then(() => {
            if (submitter && submitter.name) {
              const hidden = document.createElement('input');
              hidden.type = 'hidden';
              hidden.name = submitter.name;
              hidden.value = submitter.value;
              form.appendChild(hidden);
            }
            form.submit();
          });
        }
      });
    }
  };

  const initGalleryUploader = () => {
    const zone = document.getElementById('galleryDropZone');
    const input = document.getElementById('galleryPhotoInput');
    const list = document.getElementById('galleryPendingList');
    const status = document.getElementById('galleryPendingStatus');
    const errorBox = document.getElementById('galleryUploadError');
    if (!zone || !input || !list || !status) return;

    const maxTotal = parseInt(zone.dataset.max || '12', 10);
    const existingChecks = [...document.querySelectorAll('input[name="remove_gallery[]"]')];
    let queued = [];
    let objectUrls = [];

    const keptExistingCount = () => existingChecks.filter(cb => !cb.checked).length;

    const syncInput = () => {
      const dt = new DataTransfer();
      queued.forEach(file => dt.items.add(file));
      input.files = dt.files;
    };

    const render = () => {
      objectUrls.forEach(url => URL.revokeObjectURL(url));
      objectUrls = [];
      list.replaceChildren();
      const kept = keptExistingCount();
      const free = Math.max(0, maxTotal - kept - queued.length);
      if (queued.length === 0) {
        status.textContent = kept > 0
          ? `В галерее сейчас: ${kept} · можно добавить ещё до ${free} фото (любые пропорции 16:9 / 9:16 / 1:1)`
          : `Можно добавить до ${maxTotal} фото (по одному или пачкой, любые пропорции 16:9 / 9:16 / 1:1)`;
        list.hidden = true;
        return;
      }
      status.textContent = `Готово к загрузке: ${queued.length} · ещё свободно мест: ${free}`;
      list.hidden = false;

      queued.forEach((file, index) => {
        const url = URL.createObjectURL(file);
        objectUrls.push(url);
        const item = document.createElement('div');
        item.className = 'upload-tile';
        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'upload-tile-remove';
        removeBtn.setAttribute('aria-label', `Убрать ${file.name}`);
        removeBtn.textContent = '×';
        removeBtn.addEventListener('click', () => {
          queued.splice(index, 1);
          syncInput();
          render();
        });
        const img = document.createElement('img');
        img.src = url;
        img.alt = file.name;
        const caption = document.createElement('span');
        caption.className = 'upload-tile-name';
        caption.title = file.name;
        caption.textContent = file.name;
        const sizeEl = document.createElement('small');
        sizeEl.textContent = formatSize(file.size);
        item.append(removeBtn, img, caption, sizeEl);
        list.appendChild(item);
      });
    };

    const addFiles = incoming => {
      const errors = [];
      const kept = keptExistingCount();
      for (const file of incoming) {
        const err = validateFile(file);
        if (err) {
          errors.push(err);
          continue;
        }
        const duplicate = queued.some(f => f.name === file.name && f.size === file.size && f.lastModified === file.lastModified);
        if (duplicate) continue;
        if (kept + queued.length >= maxTotal) {
          errors.push(`Достигнут лимит ${maxTotal} доп. фото для одного товара.`);
          break;
        }
        queued.push(file);
      }
      syncInput();
      if (errorBox) {
        errorBox.textContent = errors.join(' ');
        errorBox.hidden = errors.length === 0;
      }
      render();
    };

    input.addEventListener('change', () => {
      const picked = [...(input.files || [])];
      if (picked.length) addFiles(picked);
      else syncInput();
    });
    wireDropzone(zone, addFiles);

    existingChecks.forEach(cb => {
      cb.addEventListener('change', () => {
        cb.closest('.gallery-item')?.classList.toggle('is-removing', cb.checked);
        render();
      });
    });

    render();
  };

  initMainPhoto();
  initGalleryUploader();
})();
