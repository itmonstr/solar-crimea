/* ==========================================================================
   ДЭМ (Дом · Энергия · Монтаж) — интерактивная логика
   ========================================================================== */

document.addEventListener('DOMContentLoaded', () => {
  initHeader();
  initMobileMenu();
  initMarquee();
  initReveal();
  initCounters();
  initCalculator();
  initPortfolio();
  initCatalog();
  initFAQ();
  initModals();
  initPhoneMask();
  initDepthEffects();
  initMobileKitRail();
  initHeroVideo();
});

function initHeroVideo() {
  const video = document.getElementById('heroVideo');
  const toggle = document.getElementById('heroVideoToggle');
  if (!video || !toggle) return;
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const autoAllowed = !reducedMotion.matches && !navigator.connection?.saveData;

  let inView = true;
  let manuallyPaused = false;
  const showPlayControl = () => {
    toggle.hidden = false;
    toggle.innerHTML = 'Включить видео <span aria-hidden="true">▶</span>';
    toggle.setAttribute('aria-label', 'Включить фоновое видео');
    toggle.setAttribute('aria-pressed', 'false');
  };
  const showPauseControl = () => {
    toggle.hidden = false;
    toggle.innerHTML = 'Пауза <span aria-hidden="true">Ⅱ</span>';
    toggle.setAttribute('aria-label', 'Остановить фоновое видео');
    toggle.setAttribute('aria-pressed', 'true');
  };
  const play = () => {
    if (manuallyPaused || !inView || document.hidden) return;
    if (!video.getAttribute('src')) {
      video.src = video.dataset.src;
      video.load();
    }
    video.play().catch(showPlayControl);
  };
  video.addEventListener('playing', () => {
    video.classList.add('is-ready');
    showPauseControl();
  });
  video.addEventListener('error', () => {
    video.classList.remove('is-ready');
    toggle.hidden = true;
  });
  toggle.addEventListener('click', () => {
    if (video.paused) {
      manuallyPaused = false;
      play();
    } else {
      manuallyPaused = true;
      video.pause();
      showPlayControl();
    }
  });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) video.pause();
    else if (autoAllowed) play();
  });
  if ('IntersectionObserver' in window) {
    new IntersectionObserver(entries => {
      inView = entries[0].isIntersecting;
      if (inView && autoAllowed) play();
      else if (!inView) video.pause();
    }, { threshold: .05 }).observe(video);
  }
  if (autoAllowed) play();
  else showPlayControl();
}

function initMobileKitRail() {
  const rail = document.querySelector('#kits .menu');
  if (!rail) return;
  const controls = document.createElement('div');
  controls.className = 'mobile-rail-nav';
  controls.innerHTML = '<span>Выберите мощность <span class="rail-count">01 / 03</span></span><div><button type="button" aria-label="Предыдущий комплект">←</button><button type="button" aria-label="Следующий комплект">→</button></div>';
  rail.before(controls);
  rail.tabIndex = 0;
  rail.setAttribute('aria-label', 'Готовые комплекты: прокрутите, чтобы сравнить');
  const [prev, next] = controls.querySelectorAll('button');
  const count = controls.querySelector('.rail-count');
  const getCards = () => [...rail.children];
  const update = () => {
    const cards = getCards();
    if (!cards.length) {
      controls.hidden = true;
      return;
    }
    controls.hidden = false;
    const step = (cards[0].offsetWidth || 280) + 14;
    const position = Math.max(0, rail.scrollLeft);
    const end = Math.max(0, rail.scrollWidth - rail.clientWidth);
    const index = end - position < 3 ? cards.length - 1 : Math.min(cards.length - 1, Math.round(position / step));
    count.textContent = `${String(index + 1).padStart(2, '0')} / ${String(cards.length).padStart(2, '0')}`;
    prev.disabled = position < 3;
    next.disabled = end - position < 3;
  };
  const move = direction => {
    const cards = getCards();
    if (!cards.length) return;
    rail.scrollBy({ left: direction * ((cards[0].offsetWidth || 280) + 14), behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
  };
  prev.addEventListener('click', () => move(-1));
  next.addEventListener('click', () => move(1));
  rail.addEventListener('scroll', update, { passive: true });
  rail.addEventListener('kits:updated', update);
  window.addEventListener('resize', update, { passive: true });
  rail.addEventListener('keydown', event => {
    if (event.target !== rail || !window.matchMedia('(max-width: 600px)').matches) return;
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      event.preventDefault();
      move(event.key === 'ArrowLeft' ? -1 : 1);
    }
  });
  update();
}

function initDepthEffects() {
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const pointer = window.matchMedia('(hover: hover) and (pointer: fine)');
  document.querySelectorAll('[data-depth]').forEach(surface => {
    surface.addEventListener('pointermove', event => {
      if (motion.matches || !pointer.matches) return;
      const bounds = surface.getBoundingClientRect();
      const x = (event.clientX - bounds.left) / bounds.width - .5;
      const y = (event.clientY - bounds.top) / bounds.height - .5;
      surface.style.setProperty('--tilt-x', `${-y * 5}deg`);
      surface.style.setProperty('--tilt-y', `${x * 7}deg`);
    }, { passive: true });
    surface.addEventListener('pointerleave', () => {
      surface.style.removeProperty('--tilt-x');
      surface.style.removeProperty('--tilt-y');
    });
  });
  const sculpture = document.querySelector('.energy-scene');
  if (sculpture && 'IntersectionObserver' in window) {
    new IntersectionObserver(entries => {
      sculpture.classList.toggle('is-paused', !entries[0].isIntersecting);
    }).observe(sculpture);
  }
}

/* ============================ 1. ШАПКА ============================ */
function initHeader() {
  const header = document.getElementById('header');
  if (!header) return;
  const onScroll = () => {
    header.classList.toggle('scrolled', window.scrollY > 10);
  };
  onScroll();
  window.addEventListener('scroll', onScroll, { passive: true });
}

/* ============================ 2. МОБИЛЬНОЕ МЕНЮ ============================ */
function initMobileMenu() {
  const burger = document.getElementById('burgerToggle');
  const menu = document.getElementById('navMenu');
  if (!burger || !menu) return;

  burger.addEventListener('click', () => {
    const open = menu.classList.toggle('open');
    burger.classList.toggle('open', open);
    burger.setAttribute('aria-expanded', String(open));
    document.body.style.overflow = open ? 'hidden' : '';
  });

  menu.querySelectorAll('.nav-item').forEach(link => {
    link.addEventListener('click', () => {
      menu.classList.remove('open');
      burger.classList.remove('open');
      burger.setAttribute('aria-expanded', 'false');
      document.body.style.overflow = '';
    });
  });
}

/* ============================ 3. БЕГУЩАЯ СТРОКА ============================ */
function initMarquee() {
  const track = document.querySelector('.marquee-track');
  if (!track) return;
  // Дублируем содержимое для бесшовного зацикливания
  track.innerHTML += track.innerHTML;
}

/* ============================ 4. ПОЯВЛЕНИЕ ПРИ СКРОЛЛЕ ============================ */
function initReveal() {
  const items = document.querySelectorAll('.reveal');
  if (!items.length) return;

  if (!('IntersectionObserver' in window)) {
    items.forEach(el => el.classList.add('is-visible'));
    return;
  }

  const observer = new IntersectionObserver((entries) => {
    entries.forEach(entry => {
      if (entry.isIntersecting) {
        entry.target.classList.add('is-visible');
        observer.unobserve(entry.target);
      }
    });
  }, { threshold: 0.12, rootMargin: '0px 0px -40px 0px' });

  items.forEach(el => observer.observe(el));
}

/* ============================ 5. СЧЁТЧИКИ ============================ */
function initCounters() {
  const counters = document.querySelectorAll('.counter');
  if (!counters.length) return;

  const animate = (el) => {
    const target = parseInt(el.getAttribute('data-count'), 10) || 0;
    const duration = 1600;
    const start = performance.now();

    const tick = (now) => {
      const progress = Math.min((now - start) / duration, 1);
      const eased = 1 - Math.pow(1 - progress, 3); // easeOutCubic
      el.textContent = Math.round(target * eased).toLocaleString('ru-RU');
      if (progress < 1) requestAnimationFrame(tick);
    };
    requestAnimationFrame(tick);
  };

  const observer = new IntersectionObserver((entries) => {
    entries.forEach(entry => {
      if (entry.isIntersecting) {
        animate(entry.target);
        observer.unobserve(entry.target);
      }
    });
  }, { threshold: 0.5 });

  counters.forEach(el => observer.observe(el));
}

/* ============================ 6. КАЛЬКУЛЯТОР ============================ */
function initCalculator() {
  const propTabs = document.querySelectorAll('#propTypeTabs .calc-tab');
  const taskTabs = document.querySelectorAll('#taskTabs .calc-tab');
  const slider = document.getElementById('sliderArea');
  const areaCounter = document.getElementById('areaCounter');

  if (!propTabs.length) return;

  const kitDisplay = document.getElementById('calcKitDisplay');
  const inverterDisplay = document.getElementById('calcInverterDisplay');
  const panelsDisplay = document.getElementById('calcPanelsDisplay');
  const batteryDisplay = document.getElementById('calcBatteryDisplay');
  const noteDisplay = document.getElementById('calcNoteDisplay');
  const ctaBtn = document.getElementById('calcCtaBtn');

  let currentType = 'cottage';
  let currentTask = 'autonomy';
  let currentArea = 160;

  function update() {
    let kitName = 'Комплект №2 (8 кВт)';
    let invPower = '8 кВт';
    let panelsCount = '16 шт.';
    let batteryCap = '314 А·ч';
    let note = 'Оптимальное решение для постоянного проживания семьи: питание котла, холодильников, кондиционеров и насосов.';

    if (currentType === 'dacha' || (currentArea <= 80 && currentTask !== 'autonomy')) {
      kitName = 'Комплект №1 (6 кВт)';
      invPower = '6 кВт';
      panelsCount = '8 шт.';
      batteryCap = '100 А·ч';
      note = 'Экономичный стартовый комплект для дачи или сезонного отдыха: надёжный резерв и покрытие основных нагрузок.';
    } else if (currentArea >= 220 || currentType === 'hotel') {
      kitName = 'Комплект №3 (15 кВт, 3 фазы)';
      invPower = '15 кВт';
      panelsCount = '24 шт.';
      batteryCap = '314 А·ч';
      note = 'Трёхфазная станция повышенной мощности для больших резиденций, мини-отелей и коттеджей с электроотоплением.';
    }

    if (kitDisplay) kitDisplay.textContent = kitName;
    if (inverterDisplay) inverterDisplay.textContent = invPower;
    if (panelsDisplay) panelsDisplay.textContent = panelsCount;
    if (batteryDisplay) batteryDisplay.textContent = batteryCap;
    if (noteDisplay) noteDisplay.textContent = note;

    if (ctaBtn) {
      ctaBtn.onclick = () => openLeadModal(`Заказ по калькулятору: ${kitName}`, 'email_only');
    }
  }

  propTabs.forEach(tab => {
    tab.addEventListener('click', () => {
      propTabs.forEach(t => t.classList.remove('active'));
      tab.classList.add('active');
      currentType = tab.getAttribute('data-type');
      update();
    });
  });

  taskTabs.forEach(tab => {
    tab.addEventListener('click', () => {
      taskTabs.forEach(t => t.classList.remove('active'));
      tab.classList.add('active');
      currentTask = tab.getAttribute('data-task');
      update();
    });
  });

  if (slider && areaCounter) {
    slider.addEventListener('input', (e) => {
      currentArea = parseInt(e.target.value, 10);
      areaCounter.textContent = `${currentArea} м²`;
      update();
    });
  }

  update();
}

/* ============================ 7. ПОРТФОЛИО ============================ */
function initPortfolio() {
  const filterBtns = document.querySelectorAll('.filter-btn');
  const tiles = document.querySelectorAll('.gallery-tile');
  const lightbox = document.getElementById('lightbox');
  const lightboxImg = document.getElementById('lightboxImg');
  const lightboxTitle = document.getElementById('lightboxTitle');
  const closeBtn = document.getElementById('closeLightbox');

  filterBtns.forEach(btn => {
    btn.addEventListener('click', () => {
      filterBtns.forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      const f = btn.getAttribute('data-filter');

      tiles.forEach(tile => {
        const cat = tile.getAttribute('data-cat');
        tile.style.display = (f === 'all' || cat === f) ? 'block' : 'none';
      });
    });
  });

  tiles.forEach(tile => {
    tile.addEventListener('click', () => {
      const src = tile.getAttribute('data-full');
      const name = tile.getAttribute('data-name');
      if (lightbox && lightboxImg) {
        lightboxImg.src = src;
        if (lightboxTitle) lightboxTitle.textContent = name;
        lightbox.classList.add('open');
        document.body.style.overflow = 'hidden';
      }
    });
  });

  const closeLightbox = () => {
    if (lightbox) {
      lightbox.classList.remove('open');
      document.body.style.overflow = '';
    }
  };

  if (closeBtn) closeBtn.addEventListener('click', closeLightbox);
  if (lightbox) lightbox.addEventListener('click', (e) => {
    if (e.target === lightbox) closeLightbox();
  });
}

/* ============================ 8. КАТАЛОГ ============================ */
async function initCatalog() {
  const container = document.getElementById('catCardsContainer');
  if (!container) return;
  const catalogueOrigin = location.hostname.endsWith('github.io') ? 'https://sundem.ru/' : document.baseURI;
  const categoryNames = { panels: 'Солнечные панели', pecron: 'Зарядные станции', inverters: 'Инверторы', batteries: 'Аккумуляторы' };
  const resolveImage = src => (src ? new URL(src, catalogueOrigin).href : new URL('assets/logo-mark.svg', document.baseURI).href);
  const parseLines = text => String(text || '')
    .split(/\r?\n/)
    .map(line => line.replace(/^\s*[-•–—*]+\s*/, '').trim())
    .filter(Boolean);
  const parseSpecs = text => parseLines(text).map(line => {
    const sep = line.includes('|') ? '|' : (line.includes('—') ? '—' : (line.includes(':') ? ':' : null));
    if (!sep) return [line, ''];
    const idx = line.indexOf(sep);
    return [line.slice(0, idx).trim(), line.slice(idx + 1).trim()];
  }).filter(([label, value]) => label || value);

  const bindTilt = surface => {
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const pointer = window.matchMedia('(hover: hover) and (pointer: fine)');
    surface.addEventListener('pointermove', event => {
      if (motion.matches || !pointer.matches) return;
      const bounds = surface.getBoundingClientRect();
      const x = (event.clientX - bounds.left) / bounds.width - .5;
      const y = (event.clientY - bounds.top) / bounds.height - .5;
      surface.style.setProperty('--tilt-x', `${-y * 5}deg`);
      surface.style.setProperty('--tilt-y', `${x * 7}deg`);
    }, { passive: true });
    surface.addEventListener('pointerleave', () => {
      surface.style.removeProperty('--tilt-x');
      surface.style.removeProperty('--tilt-y');
    });
  };

  const renderKits = kits => {
    const rail = document.querySelector('#kits .menu');
    if (!rail || !Array.isArray(kits)) return;
    const nodes = kits.map((kit, idx) => {
      const article = document.createElement('article');
      article.className = kit.highlight ? 'menu-row menu-row--hl' : 'menu-row';
      if (kit.id) article.dataset.kitId = kit.id;

      const top = document.createElement('div');
      top.className = 'kit-card-top';
      const labelSpan = document.createElement('span');
      labelSpan.textContent = kit.label || `Комплект / ${String(idx + 1).padStart(2, '0')}`;
      const badgeSpan = document.createElement('span');
      if (kit.highlight) badgeSpan.className = 'menu-flag';
      badgeSpan.textContent = kit.badge || (kit.highlight ? 'Хит продаж' : 'Под ключ');
      top.append(labelSpan, badgeSpan);

      const visual = document.createElement('figure');
      visual.className = 'kit-visual';
      visual.setAttribute('data-depth', '');
      const img = document.createElement('img');
      img.className = 'menu-thumb';
      img.src = resolveImage(kit.image);
      img.alt = kit.name ? `${kit.name} — комплект ${kit.power || ''} ${kit.unit || 'кВт'}`.trim() : 'Солнечный комплект';
      img.loading = 'lazy';
      visual.append(img);
      if (kit.image_note) {
        const imgNote = document.createElement('span');
        imgNote.className = 'kit-image-note';
        imgNote.textContent = kit.image_note;
        visual.append(imgNote);
      }
      bindTilt(visual);

      const content = document.createElement('div');
      content.className = 'kit-card-content';
      const power = document.createElement('div');
      power.className = 'menu-power';
      const powerNum = document.createElement('span');
      powerNum.className = 'power-number';
      powerNum.textContent = kit.power || '';
      const powerUnit = document.createElement('span');
      powerUnit.className = 'power-unit';
      powerUnit.textContent = kit.unit || 'кВт';
      power.append(powerNum, powerUnit);

      const body = document.createElement('div');
      body.className = 'menu-body';
      const title = document.createElement('h3');
      title.className = 'menu-name';
      title.textContent = kit.name || '';
      const features = document.createElement('p');
      features.className = 'menu-features';
      features.textContent = kit.features || '';
      body.append(title, features);
      if (kit.note) {
        const note = document.createElement('p');
        note.className = 'menu-note';
        note.textContent = kit.note;
        body.append(note);
      }

      const bottom = document.createElement('div');
      bottom.className = 'kit-card-bottom';
      const phase = document.createElement('span');
      phase.className = 'kit-phase';
      phase.textContent = kit.phase || '';
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = kit.highlight ? 'btn btn-primary open-lead-modal' : 'btn btn-outline open-lead-modal';
      const leadTitle = kit.lead_title || `Заказ: ${kit.name || 'Комплект'} (${kit.power || ''} ${kit.unit || 'кВт'})`.trim();
      btn.dataset.title = leadTitle;
      btn.innerHTML = 'Подробнее <span aria-hidden="true">↗</span>';
      btn.addEventListener('click', () => openLeadModal(leadTitle));
      bottom.append(phase, btn);

      content.append(power, body, bottom);
      article.append(top, visual, content);
      return article;
    });
    rail.replaceChildren(...nodes);
    rail.dispatchEvent(new Event('kits:updated'));
    const railCount = document.querySelector('#kits .rail-count');
    if (railCount && nodes.length) {
      railCount.textContent = `01 / ${String(nodes.length).padStart(2, '0')}`;
    }
  };

  const renderEquipment = equipmentList => {
    const zig = document.querySelector('#equipment .zig');
    if (!zig || !Array.isArray(equipmentList)) return;
    const nodes = equipmentList.map((eq, idx) => {
      const row = document.createElement('div');
      const isRev = idx % 2 === 1;
      row.className = isRev ? 'zig-row zig-row--rev' : 'zig-row';
      if (eq.id) row.dataset.equipId = eq.id;

      const media = document.createElement('div');
      media.className = 'zig-media';
      const img = document.createElement('img');
      img.src = resolveImage(eq.image);
      img.alt = eq.name || 'Оборудование';
      img.loading = 'lazy';
      media.append(img);

      const body = document.createElement('div');
      body.className = 'zig-body';
      if (eq.tag) {
        const tag = document.createElement('span');
        tag.className = 'zig-tag';
        tag.textContent = eq.tag;
        body.append(tag);
      }
      const h3 = document.createElement('h3');
      h3.textContent = eq.name || '';
      const p = document.createElement('p');
      p.textContent = eq.description || '';
      body.append(h3, p);
      if (eq.chip) {
        const chip = document.createElement('span');
        chip.className = 'zig-chip';
        chip.textContent = eq.chip;
        body.append(chip);
      }

      if (isRev) row.append(body, media);
      else row.append(media, body);
      return row;
    });
    zig.replaceChildren(...nodes);
  };

  try {
    const response = await fetch(new URL('api/catalog.php?view=storefront', catalogueOrigin), { cache: 'no-store' });
    if (!response.ok) throw new Error('Catalog unavailable');
    const { products, categories, kits, equipment } = await response.json();
    if (!categories || !Array.isArray(products) || !products.every(item => item && typeof item.name === 'string')) {
      throw new Error('Invalid catalog');
    }
    if (Array.isArray(kits)) renderKits(kits);
    if (Array.isArray(equipment)) renderEquipment(equipment);
    const rows = products.map(item => {
      const card = document.createElement('div');
      card.className = 'product-row';
      card.dataset.id = item.id || '';
      card.dataset.group = item.group;
      card.dataset.description = item.description || '';
      card.dataset.purpose = item.purpose || '';
      card.dataset.specs = item.specs || '';
      const gallery = Array.isArray(item.gallery) ? item.gallery.filter(Boolean) : [];
      card.dataset.gallery = JSON.stringify(gallery.map(resolveImage));
      card.innerHTML = '<div class="pl-info"><span class="pl-name"></span><span class="pl-model"></span><span class="pl-lead"></span></div><span class="pl-price"></span><button type="button" class="btn btn-primary btn-sm">Заказать</button>';
      const image = document.createElement('img');
      image.className = 'pl-thumb';
      image.alt = item.image ? item.name : '';
      image.loading = 'lazy';
      image.src = resolveImage(item.image);
      card.prepend(image);
      card.querySelector('.pl-name').textContent = item.name;
      card.querySelector('.pl-model').textContent = item.model || '';
      const lead = card.querySelector('.pl-lead');
      if (item.description) lead.textContent = item.description;
      else lead.remove();
      card.querySelector('.pl-price').textContent = item.price;
      card.querySelector('button').addEventListener('click', () => openLeadModal(`Заказ: ${item.name}`));
      return card;
    });
    container.replaceChildren(...rows);
    const tabs = container.parentElement.querySelector('.catalog-tabs');
    if (tabs) {
      const buttons = [['all', 'Все'], ...Object.entries(categories)].map(([key, title]) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = key === 'all' ? 'catalog-tab active' : 'catalog-tab';
        button.dataset.tab = key;
        button.textContent = title;
        return button;
      });
      tabs.replaceChildren(...buttons);
    }
    Object.assign(categoryNames, categories);
  } catch {
    // The static catalogue stays available if the server cannot be reached.
  }
  const tabBtns = document.querySelectorAll('.catalog-tab');
  const cards = document.querySelectorAll('.product-row');

  const categoryCopy = {
    panels: 'Высокоэффективная солнечная панель для стационарной электростанции. Подходит для установки на кровле и наземной конструкции.',
    inverters: 'Гибридный инвертор управляет солнечной генерацией, аккумулятором и сетью. Подбирается по мощности и числу фаз объекта.',
    batteries: 'Аккумуляторный блок сохраняет выработанную энергию для вечернего потребления и резервного питания.',
    pecron: 'Портативное решение для автономного питания. Удобно для поездок, дачи и резервного использования.'
  };
  const productCopy = [
    ['JINKO', 'Панель мощностью 640 Вт с технологией N-Type TOPCon. Основа для стационарной солнечной станции на кровле или наземной конструкции.'],
    ['PECRON 300', 'Портативная солнечная панель мощностью 300 Вт. Помогает заряжать совместимую станцию вдали от розетки.'],
    ['PECRON 200', 'Компактная портативная панель мощностью 200 Вт для поездок, дачи и мобильной системы питания.'],
    ['E3800LFP', 'Портативная электростанция мощностью 4200 Вт с запасом энергии 3840 Вт·ч для автономного и резервного питания.'],
    ['E2400LFP', 'Портативная электростанция мощностью 2400 Вт с ёмкостью 2048 Вт·ч для дома, дачи и выездных задач.'],
    ['E1500LFP', 'Портативная электростанция мощностью 2200 Вт с ёмкостью 1536 Вт·ч для питания техники при отключениях.'],
    ['Deye на 6', 'Однофазный гибридный инвертор 6 кВт для управления солнечной генерацией, аккумулятором и резервным питанием дома.'],
    ['Deye на 8', 'Однофазный гибридный инвертор 8 кВт для станции с увеличенной нагрузкой и аккумуляторным резервом.'],
    ['Deye на 15', 'Трёхфазный гибридный инвертор 15 кВт для крупного дома или объекта с трёхфазным подключением.'],
    ['Dyness 5.12', 'Аккумуляторный блок 5,12 кВт·ч, 100 А·ч. Сохраняет дневную генерацию для вечернего потребления и резерва.'],
    ['Dyness 16.076', 'Аккумуляторный блок 16,076 кВт·ч, 314 А·ч для системы с большим запасом автономной энергии.']
  ];

  const detail = document.createElement('div');
  detail.className = 'product-detail-modal';
  detail.setAttribute('role', 'dialog');
  detail.setAttribute('aria-modal', 'true');
  detail.setAttribute('aria-label', 'Карточка товара');
  detail.innerHTML = [
    '<div class="product-detail-panel">',
    '  <button class="product-detail-close" type="button" aria-label="Закрыть описание">×</button>',
    '  <div class="product-detail-image">',
    '    <div class="product-detail-stage">',
    '      <button class="product-gallery-nav product-gallery-prev" type="button" aria-label="Предыдущее фото" hidden>‹</button>',
    '      <img class="product-detail-main-img" alt="" title="Нажмите, чтобы увеличить">',
    '      <button class="product-gallery-nav product-gallery-next" type="button" aria-label="Следующее фото" hidden>›</button>',
    '      <button class="product-zoom-hint" type="button" aria-label="Открыть фото на весь экран">Увеличить ⤢</button>',
    '      <span class="product-gallery-counter" hidden></span>',
    '    </div>',
    '    <div class="product-detail-thumbs" hidden></div>',
    '  </div>',
    '  <div class="product-detail-copy">',
    '    <span class="product-detail-category"></span>',
    '    <h3 class="product-detail-title"></h3>',
    '    <p class="product-detail-model"></p>',
    '    <p class="product-detail-description"></p>',
    '    <section class="product-detail-block product-detail-purpose" hidden>',
    '      <h4>Для чего подходит</h4>',
    '      <ul class="product-purpose-list"></ul>',
    '    </section>',
    '    <section class="product-detail-block product-detail-specs" hidden>',
    '      <h4>Технические детали</h4>',
    '      <dl class="product-specs-list"></dl>',
    '    </section>',
    '    <div class="product-detail-bottom">',
    '      <strong class="product-detail-price"></strong>',
    '      <button class="btn btn-primary product-detail-order" type="button">Оставить заявку</button>',
    '    </div>',
    '    <a class="product-detail-admin-link" href="/admindem/" hidden>✎ Редактировать этот товар в админке</a>',
    '    <p class="product-detail-note">Подбор, доставка и монтаж под ключ · Севастополь и Крым</p>',
    '  </div>',
    '</div>'
  ].join('');
  document.body.appendChild(detail);

  const zoom = document.createElement('div');
  zoom.className = 'product-zoom-modal';
  zoom.setAttribute('role', 'dialog');
  zoom.setAttribute('aria-modal', 'true');
  zoom.setAttribute('aria-label', 'Просмотр фото на весь экран');
  zoom.innerHTML = [
    '<button class="product-zoom-close" type="button" aria-label="Закрыть просмотр">×</button>',
    '<button class="product-zoom-nav product-zoom-prev" type="button" aria-label="Предыдущее фото" hidden>‹</button>',
    '<figure class="product-zoom-figure">',
    '  <img class="product-zoom-img" alt="">',
    '  <figcaption class="product-zoom-caption"></figcaption>',
    '</figure>',
    '<button class="product-zoom-nav product-zoom-next" type="button" aria-label="Следующее фото" hidden>›</button>'
  ].join('');
  document.body.appendChild(zoom);

  const mainImg = detail.querySelector('.product-detail-main-img');
  const prevBtn = detail.querySelector('.product-gallery-prev');
  const nextBtn = detail.querySelector('.product-gallery-next');
  const zoomHintBtn = detail.querySelector('.product-zoom-hint');
  const counterEl = detail.querySelector('.product-gallery-counter');
  const thumbsEl = detail.querySelector('.product-detail-thumbs');
  const zoomImg = zoom.querySelector('.product-zoom-img');
  const zoomCaption = zoom.querySelector('.product-zoom-caption');
  const zoomPrev = zoom.querySelector('.product-zoom-prev');
  const zoomNext = zoom.querySelector('.product-zoom-next');
  let activePhotos = [];
  let activePhotoIndex = 0;
  let activeProductName = '';

  const setActivePhoto = idx => {
    if (!activePhotos.length) return;
    activePhotoIndex = (idx + activePhotos.length) % activePhotos.length;
    const src = activePhotos[activePhotoIndex];
    mainImg.src = src;
    counterEl.textContent = `${activePhotoIndex + 1} / ${activePhotos.length}`;
    thumbsEl.querySelectorAll('button').forEach((btn, i) => {
      btn.classList.toggle('is-active', i === activePhotoIndex);
    });
    if (zoom.classList.contains('open')) {
      zoomImg.src = src;
      zoomImg.alt = activeProductName;
      zoomCaption.textContent = activePhotos.length > 1
        ? `${activeProductName} · ${activePhotoIndex + 1} / ${activePhotos.length}`
        : activeProductName;
    }
  };
  prevBtn.addEventListener('click', () => setActivePhoto(activePhotoIndex - 1));
  nextBtn.addEventListener('click', () => setActivePhoto(activePhotoIndex + 1));
  zoomPrev.addEventListener('click', () => setActivePhoto(activePhotoIndex - 1));
  zoomNext.addEventListener('click', () => setActivePhoto(activePhotoIndex + 1));

  const openZoom = () => {
    if (!activePhotos.length) return;
    const multi = activePhotos.length > 1;
    zoomPrev.hidden = !multi;
    zoomNext.hidden = !multi;
    zoom.classList.add('open');
    setActivePhoto(activePhotoIndex);
    zoom.querySelector('.product-zoom-close').focus();
  };
  const closeZoom = () => {
    if (!zoom.classList.contains('open')) return;
    zoom.classList.remove('open');
    detail.querySelector('.product-detail-close').focus();
  };
  mainImg.addEventListener('click', openZoom);
  zoomHintBtn.addEventListener('click', openZoom);
  zoom.querySelector('.product-zoom-close').addEventListener('click', closeZoom);
  zoom.addEventListener('click', e => { if (e.target === zoom) closeZoom(); });

  const closeDetail = () => {
    zoom.classList.remove('open');
    detail.classList.remove('open');
    document.body.style.overflow = '';
  };
  detail.querySelector('.product-detail-close').addEventListener('click', closeDetail);
  detail.addEventListener('click', e => { if (e.target === detail) closeDetail(); });
  document.addEventListener('keydown', e => {
    if (zoom.classList.contains('open')) {
      if (e.key === 'Escape') { e.stopImmediatePropagation(); closeZoom(); }
      else if (e.key === 'ArrowLeft' && activePhotos.length > 1) setActivePhoto(activePhotoIndex - 1);
      else if (e.key === 'ArrowRight' && activePhotos.length > 1) setActivePhoto(activePhotoIndex + 1);
      return;
    }
    if (!detail.classList.contains('open')) return;
    if (e.key === 'Escape') closeDetail();
    else if (e.key === 'ArrowLeft' && activePhotos.length > 1) setActivePhoto(activePhotoIndex - 1);
    else if (e.key === 'ArrowRight' && activePhotos.length > 1) setActivePhoto(activePhotoIndex + 1);
  });

  cards.forEach(card => {
    const name = card.querySelector('.pl-name')?.textContent || '';
    const model = card.querySelector('.pl-model')?.textContent || '';
    const price = card.querySelector('.pl-price')?.textContent || '';
    const img = card.querySelector('.pl-thumb');
    const nameEl = card.querySelector('.pl-name');
    const group = card.dataset.group;
    const detailsBtn = document.createElement('button');
    detailsBtn.className = 'product-details-btn';
    detailsBtn.type = 'button';
    detailsBtn.textContent = 'Подробнее ↗';
    detailsBtn.setAttribute('aria-label', `Подробнее о ${name}`);
    card.appendChild(detailsBtn);

    const showDetail = () => {
      let extraPhotos = [];
      try {
        const parsed = JSON.parse(card.dataset.gallery || '[]');
        if (Array.isArray(parsed)) extraPhotos = parsed.filter(Boolean);
      } catch {}
      activePhotos = [img?.src, ...extraPhotos].filter((src, i, arr) => src && arr.indexOf(src) === i);
      activePhotoIndex = 0;
      activeProductName = name;
      mainImg.alt = name;
      const multi = activePhotos.length > 1;
      prevBtn.hidden = !multi;
      nextBtn.hidden = !multi;
      counterEl.hidden = !multi;
      thumbsEl.hidden = !multi;
      thumbsEl.replaceChildren();
      if (multi) {
        activePhotos.forEach((src, i) => {
          const thumbBtn = document.createElement('button');
          thumbBtn.type = 'button';
          thumbBtn.className = 'product-detail-thumb';
          thumbBtn.setAttribute('aria-label', `Фото ${i + 1}`);
          const thumbImg = document.createElement('img');
          thumbImg.src = src;
          thumbImg.alt = '';
          thumbBtn.appendChild(thumbImg);
          thumbBtn.addEventListener('click', () => setActivePhoto(i));
          thumbsEl.appendChild(thumbBtn);
        });
      }
      setActivePhoto(0);

      detail.querySelector('.product-detail-category').textContent = categoryNames[group] || 'Оборудование';
      detail.querySelector('.product-detail-title').textContent = name;
      const modelEl = detail.querySelector('.product-detail-model');
      modelEl.textContent = model;
      modelEl.hidden = !model;

      const introText = card.dataset.description || productCopy.find(([key]) => name.includes(key))?.[1] || categoryCopy[group] || '';
      const descEl = detail.querySelector('.product-detail-description');
      descEl.textContent = introText;
      descEl.hidden = !introText;

      const purposeLines = parseLines(card.dataset.purpose);
      const purposeSection = detail.querySelector('.product-detail-purpose');
      const purposeList = detail.querySelector('.product-purpose-list');
      purposeList.replaceChildren(...purposeLines.map(text => {
        const li = document.createElement('li');
        li.textContent = text;
        return li;
      }));
      purposeSection.hidden = purposeLines.length === 0;

      const specRows = parseSpecs(card.dataset.specs);
      const specsSection = detail.querySelector('.product-detail-specs');
      const specsList = detail.querySelector('.product-specs-list');
      specsList.replaceChildren(...specRows.map(([label, value]) => {
        const row = document.createElement('div');
        row.className = 'product-spec-row';
        const dt = document.createElement('dt');
        dt.textContent = label;
        const dd = document.createElement('dd');
        dd.textContent = value;
        row.append(dt, dd);
        return row;
      }));
      specsSection.hidden = specRows.length === 0;

      detail.querySelector('.product-detail-price').textContent = price;
      detail.querySelector('.product-detail-order').onclick = () => { closeDetail(); openLeadModal(`Заказ: ${name}`); };
      const adminEditLink = detail.querySelector('.product-detail-admin-link');
      if (adminEditLink) {
        const showAdminLink = document.body.dataset.adminMode === '1' && card.dataset.id;
        adminEditLink.hidden = !showAdminLink;
        if (showAdminLink) adminEditLink.href = `/admindem/?edit=${encodeURIComponent(card.dataset.id)}`;
      }
      detail.classList.add('open');
      document.body.style.overflow = 'hidden';
      detail.querySelector('.product-detail-close').focus();
    };
    detailsBtn.addEventListener('click', showDetail);
    img?.addEventListener('click', showDetail);
    nameEl?.addEventListener('click', showDetail);
  });

  const emptyFilter = document.createElement('p');
  emptyFilter.hidden = cards.length > 0;
  emptyFilter.textContent = 'В этой категории пока нет товаров.';
  container.appendChild(emptyFilter);
  tabBtns.forEach(btn => {
    btn.addEventListener('click', () => {
      tabBtns.forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      const tab = btn.getAttribute('data-tab');

      let matches = 0;
      cards.forEach(card => {
        const group = card.getAttribute('data-group');
        const visible = tab === 'all' || group === tab;
        card.style.display = visible ? 'grid' : 'none';
        if (visible) matches++;
      });
      emptyFilter.hidden = matches > 0;
    });
  });

  initAdminAccess(cards);
}

function initAdminAccess(cards) {
  const isLocalOrProd = !location.hostname.endsWith('github.io');
  const adminUrl = '/admindem/';

  // Скрытый вход для владельца: 5 быстрых кликов по логотипу в подвале или Alt+Shift+A
  const footerBrand = document.querySelector('.footer-brand');
  if (footerBrand) {
    let taps = 0;
    let tapTimer = null;
    footerBrand.addEventListener('click', () => {
      taps += 1;
      clearTimeout(tapTimer);
      if (taps >= 5) {
        taps = 0;
        window.location.href = isLocalOrProd ? adminUrl : 'https://sundem.ru/admindem/';
        return;
      }
      tapTimer = setTimeout(() => { taps = 0; }, 2200);
    });
  }
  document.addEventListener('keydown', event => {
    if (!event.altKey || !event.shiftKey || event.ctrlKey || event.metaKey) return;
    const tag = event.target?.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
    if (event.code === 'KeyA') {
      event.preventDefault();
      window.location.href = isLocalOrProd ? adminUrl : 'https://sundem.ru/admindem/';
    }
  });

  if (!isLocalOrProd) return;

  fetch('/admindem/status.php', { cache: 'no-store', credentials: 'same-origin' })
    .then(res => (res.ok ? res.json() : null))
    .then(data => {
      if (!data || data.admin !== true) return;
      document.body.dataset.adminMode = '1';

      // Верхняя плашка «Администрирование» (видна только авторизованному владельцу)
      const bar = document.createElement('div');
      bar.className = 'admin-bar';
      bar.setAttribute('role', 'region');
      bar.setAttribute('aria-label', 'Панель администрирования');
      bar.innerHTML = [
        '<div class="admin-bar-inner">',
        '  <span class="admin-bar-brand"><i aria-hidden="true"></i>ДЭМ · Администрирование</span>',
        '  <nav class="admin-bar-nav" aria-label="Быстрый переход в админку">',
        '    <a href="/admindem/">Все товары</a>',
        '    <a href="/admindem/?kits=1">Комплекты</a>',
        '    <a href="/admindem/?equipment=1">Оборудование</a>',
        '    <a href="/admindem/?edit=new" class="admin-bar-primary">+ Добавить товар</a>',
        '    <a href="/admindem/?prices=1">Цены</a>',
        '    <a href="/admindem/?categories=1">Категории</a>',
        '  </nav>',
        '  <button type="button" class="admin-bar-toggle" aria-label="Свернуть панель администрирования">Свернуть</button>',
        '</div>'
      ].join('');

      const reopen = document.createElement('button');
      reopen.type = 'button';
      reopen.className = 'admin-bar-reopen';
      reopen.textContent = 'Админ ↗';
      reopen.setAttribute('aria-label', 'Показать панель администрирования');

      const setCollapsed = collapsed => {
        document.body.classList.toggle('has-admin-bar', !collapsed);
        document.body.classList.toggle('admin-bar-collapsed', collapsed);
        bar.hidden = collapsed;
        reopen.hidden = !collapsed;
        try { sessionStorage.setItem('dem_admin_bar_collapsed', collapsed ? '1' : '0'); } catch {}
      };

      bar.querySelector('.admin-bar-toggle').addEventListener('click', () => setCollapsed(true));
      reopen.addEventListener('click', () => setCollapsed(false));

      document.body.prepend(bar);
      document.body.appendChild(reopen);
      let initiallyCollapsed = false;
      try { initiallyCollapsed = sessionStorage.getItem('dem_admin_bar_collapsed') === '1'; } catch {}
      setCollapsed(initiallyCollapsed);

      // Кнопки «✎ Изменить» прямо на карточках каталога, комплектах и оборудовании
      cards.forEach(card => {
        if (!card.dataset.id || card.querySelector('.product-admin-edit')) return;
        const link = document.createElement('a');
        link.className = 'product-admin-edit';
        link.href = `/admindem/?edit=${encodeURIComponent(card.dataset.id)}`;
        link.textContent = '✎ Изменить';
        link.setAttribute('aria-label', `Редактировать товар в админке`);
        card.appendChild(link);
      });
      document.querySelectorAll('#kits .menu-row[data-kit-id]').forEach(card => {
        if (card.querySelector('.kit-admin-edit')) return;
        const link = document.createElement('a');
        link.className = 'product-admin-edit kit-admin-edit';
        link.href = `/admindem/?edit_kit=${encodeURIComponent(card.dataset.kitId)}`;
        link.textContent = '✎ Изменить комплект';
        link.setAttribute('aria-label', 'Редактировать комплект в админке');
        card.appendChild(link);
      });
      document.querySelectorAll('#equipment .zig-row[data-equip-id]').forEach(row => {
        if (row.querySelector('.equip-admin-edit')) return;
        const link = document.createElement('a');
        link.className = 'product-admin-edit equip-admin-edit';
        link.href = `/admindem/?edit_equipment=${encodeURIComponent(row.dataset.equipId)}`;
        link.textContent = '✎ Изменить описание';
        link.setAttribute('aria-label', 'Редактировать блок оборудования в админке');
        row.appendChild(link);
      });
    })
    .catch(() => {});
}

/* ============================ 9. FAQ ============================ */
function initFAQ() {
  const items = document.querySelectorAll('.faq-item');

  items.forEach(item => {
    const q = item.querySelector('.faq-q');
    const a = item.querySelector('.faq-a');
    if (!q || !a) return;

    q.addEventListener('click', () => {
      const isActive = item.classList.contains('active');

      // Закрываем остальные
      items.forEach(other => {
        other.classList.remove('active');
        const otherA = other.querySelector('.faq-a');
        if (otherA) otherA.style.maxHeight = null;
      });

      if (!isActive) {
        item.classList.add('active');
        a.style.maxHeight = a.scrollHeight + 'px';
      }
    });
  });
}

/* ============================ 10. МОДАЛКИ ============================ */
function initModals() {
  const modal = document.getElementById('leadModal');
  const closeBtn = document.getElementById('closeLeadModal');
  const openBtns = document.querySelectorAll('.open-lead-modal');

  openBtns.forEach(btn => {
    btn.addEventListener('click', () => {
      const title = btn.getAttribute('data-title') || 'Оставить заявку';
      openLeadModal(title);
    });
  });

  const closeModal = () => {
    if (modal) {
      modal.classList.remove('open');
      document.body.style.overflow = '';
    }
  };

  if (closeBtn && modal) {
    closeBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', (e) => {
      if (e.target === modal) closeModal();
    });
  }

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      closeModal();
      const lightbox = document.getElementById('lightbox');
      if (lightbox) lightbox.classList.remove('open');
      document.body.style.overflow = '';
    }
  });
}

function openLeadModal(title, delivery = 'all') {
  const modal = document.getElementById('leadModal');
  const modalTitle = document.getElementById('modalLeadTitle');
  if (modalTitle) modalTitle.textContent = title;
  const context = modal?.querySelector('[name="context"]');
  if (context) context.value = title;
  const deliveryField = modal?.querySelector('[name="delivery"]');
  if (deliveryField) deliveryField.value = delivery;
  if (modal) {
    modal.classList.add('open');
    document.body.style.overflow = 'hidden';
  }
}

async function submitLeadForm(form, fallbackContext) {
  const button = form.querySelector('[type="submit"]');
  const originalLabel = button?.innerHTML;
  if (button) {
    button.disabled = true;
    button.textContent = 'Отправляем…';
  }
  const formData = new FormData(form);
  const payload = Object.fromEntries(formData.entries());
  payload.context = payload.context || fallbackContext;
  payload.page = window.location.href;
  const endpoint = location.hostname.endsWith('github.io')
    ? 'https://sundem.ru/api/lead.php'
    : '/api/lead.php';
  try {
    const response = await fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok || !result.ok) throw new Error(result.message || 'Ошибка отправки');
    form.reset();
    return result;
  } finally {
    if (button) {
      button.disabled = false;
      button.innerHTML = originalLabel;
    }
  }
}

async function handleLead(e) {
  e.preventDefault();
  try {
    const result = await submitLeadForm(e.target, 'Заявка на расчёт стоимости');
    showToast(result.message || 'Заявка успешно отправлена! Инженер ДЭМ перезвонит вам.');
  } catch (error) {
    showToast(error.message || 'Не удалось отправить заявку. Позвоните нам по телефону.');
  }
}

async function handleLeadSubmit(e) {
  e.preventDefault();
  try {
    const result = await submitLeadForm(e.target, document.getElementById('modalLeadTitle')?.textContent || 'Заявка с сайта');
    const modal = document.getElementById('leadModal');
    if (modal) {
      modal.classList.remove('open');
      document.body.style.overflow = '';
    }
    showToast(result.message || 'Спасибо! Ваша заявка принята инженерами ДЭМ.');
  } catch (error) {
    showToast(error.message || 'Не удалось отправить заявку. Позвоните нам по телефону.');
  }
}

function showToast(msg) {
  const toast = document.getElementById('toast');
  if (!toast) return;
  toast.textContent = msg;
  toast.classList.add('show');
  clearTimeout(toast._timer);
  toast._timer = setTimeout(() => toast.classList.remove('show'), 4000);
}

/* ============================ 11. МАСКА ТЕЛЕФОНА ============================ */
function initPhoneMask() {
  const inputs = document.querySelectorAll('.phone-mask');

  inputs.forEach(input => {
    const formatPhone = rawValue => {
      let digits = rawValue.replace(/\D/g, '');

      // When a complete number is pasted after the visible +7 prefix,
      // discard the duplicated country prefix.
      if (digits.length > 11 && (digits.startsWith('77') || digits.startsWith('78'))) {
        digits = '7' + digits.slice(2);
      }
      if (!digits) digits = '7';
      if (digits[0] === '8') digits = '7' + digits.slice(1);
      else if (digits[0] === '9') digits = '7' + digits;
      else if (digits[0] !== '7') digits = '7' + digits;

      const local = digits.slice(1, 11);
      let formatted = '+7';
      if (local.length > 0) formatted += ' (' + local.slice(0, 3);
      if (local.length >= 3) formatted += ')';
      if (local.length > 3) formatted += ' ' + local.slice(3, 6);
      if (local.length > 6) formatted += '-' + local.slice(6, 8);
      if (local.length > 8) formatted += '-' + local.slice(8, 10);
      return formatted;
    };

    input.addEventListener('focus', () => {
      if (!input.value.trim()) input.value = '+7';
    });
    input.addEventListener('input', () => {
      input.value = formatPhone(input.value);
    });
  });
}
