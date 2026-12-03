let activeAuthTypewriter = null;
let authTypewriterTimer = 0;
let authTypewriterInitialText = '';

const stopAuthTypewriter = (resetText = false) => {
  if (authTypewriterTimer) window.clearTimeout(authTypewriterTimer);
  authTypewriterTimer = 0;
  if (resetText && activeAuthTypewriter) {
    activeAuthTypewriter.textContent = authTypewriterInitialText;
  }
  activeAuthTypewriter = null;
  authTypewriterInitialText = '';
};

const startAuthTypewriter = () => {
  const terminalTypewriter = document.querySelector('[data-auth-typewriter]');
  if (terminalTypewriter === activeAuthTypewriter) return;
  stopAuthTypewriter();
  if (!terminalTypewriter ||
      !terminalTypewriter.getClientRects().length ||
      window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

  const phrases = [
    terminalTypewriter.textContent.trim(),
    terminalTypewriter.dataset.nextPhrase,
  ];
  if (!phrases.every(Boolean)) return;

  activeAuthTypewriter = terminalTypewriter;
  authTypewriterInitialText = phrases[0];
  let phraseIndex = 0;
  let characterIndex = 0;
  let deleting = false;
  const scheduleTyping = (delay) => {
    authTypewriterTimer = window.setTimeout(animateTypewriter, delay);
  };
  const animateTypewriter = () => {
    const phrase = phrases[phraseIndex];
    characterIndex += deleting ? -1 : 1;
    terminalTypewriter.textContent = phrase.slice(0, characterIndex);

    if (characterIndex === phrase.length) {
      deleting = true;
      scheduleTyping(1900);
      return;
    }

    if (characterIndex === 0 && deleting) {
      deleting = false;
      phraseIndex = (phraseIndex + 1) % phrases.length;
      scheduleTyping(300);
      return;
    }

    scheduleTyping(deleting ? 26 : 48);
  };

  terminalTypewriter.textContent = '';
  scheduleTyping(120);
};

const initializePasswordVisibility = () => {
  document.querySelectorAll('input[type="password"]').forEach((input) => {
    if (input.closest('.password-input-wrap')) return;

    const wrapper = document.createElement('span');
    wrapper.className = 'password-input-wrap';
    input.parentNode.insertBefore(wrapper, input);
    wrapper.append(input);

    const toggle = document.createElement('button');
    toggle.className = 'password-visibility-toggle';
    toggle.type = 'button';
    toggle.textContent = 'Tampilkan';
    toggle.setAttribute('aria-label', 'Tampilkan password');
    toggle.setAttribute('aria-pressed', 'false');
    wrapper.append(toggle);

    toggle.addEventListener('click', () => {
      const isVisible = input.type === 'text';
      input.type = isVisible ? 'password' : 'text';
      toggle.textContent = isVisible ? 'Tampilkan' : 'Sembunyikan';
      toggle.setAttribute('aria-label', `${isVisible ? 'Tampilkan' : 'Sembunyikan'} password`);
      toggle.setAttribute('aria-pressed', String(!isVisible));
    });
  });
};

const initializeTurboFormControls = () => {
  const initializeCustomSelect = window.__csInitializeCustomSelect;
  if (typeof initializeCustomSelect !== 'function') return;

  document.querySelectorAll('[data-school-class-picker]').forEach((picker) => {
    if (picker.dataset.registrationPickerInitialized === 'true') return;
    const schoolSelect = picker.querySelector('[data-school-select]');
    const classSelect = picker.querySelector('[data-class-select]');
    if (!schoolSelect || !classSelect) return;

    const availableClasses = Array.from(classSelect.options)
      .filter((option) => option.dataset.schoolId)
      .map((option) => ({
        id: option.value,
        schoolId: option.dataset.schoolId,
        name: option.textContent,
      }));
    const updateClassOptions = (resetSelection = false) => {
      const schoolId = schoolSelect.value;
      const selectedClassId = resetSelection ? '' : classSelect.value;
      const schoolClasses = availableClasses.filter((schoolClass) => schoolClass.schoolId === schoolId);
      const placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.textContent = schoolId
        ? (schoolClasses.length ? 'Pilih kelas' : 'Belum ada kelas aktif')
        : 'Pilih sekolah terlebih dahulu';
      classSelect.replaceChildren(placeholder);

      schoolClasses.forEach((schoolClass) => {
        const option = document.createElement('option');
        option.value = schoolClass.id;
        option.textContent = schoolClass.name;
        option.dataset.schoolId = schoolClass.schoolId;
        classSelect.append(option);
      });

      classSelect.value = schoolClasses.some((schoolClass) => schoolClass.id === selectedClassId)
        ? selectedClassId
        : '';
      classSelect.disabled = schoolId === '' || schoolClasses.length === 0;
    };

    schoolSelect.addEventListener('change', () => updateClassOptions(true));
    updateClassOptions();
    picker.dataset.registrationPickerInitialized = 'true';
  });

  document.querySelectorAll('.tutor-course-picker select[name="course_id"], select[data-custom-select]')
    .forEach((select, index) => {
      if (!select.closest('.custom-select')) initializeCustomSelect(select, index);
    });
};

document.addEventListener('turbo:before-render', () => {
  stopAuthTypewriter();
  window.__csCloseActiveCustomSelect?.();
});
document.addEventListener('turbo:before-cache', () => stopAuthTypewriter(true));
document.addEventListener('turbo:load', startAuthTypewriter);
document.addEventListener('turbo:load', initializePasswordVisibility);
document.addEventListener('turbo:load', initializeTurboFormControls);

document.addEventListener('DOMContentLoaded', () => {
  const renderTutorMarkdown = (element, source = element.textContent || '', streaming = false) => {
    const fragment = document.createDocumentFragment();
    let cursor = 0;
    const appendText = (text) => fragment.append(document.createTextNode(text));
    const appendFormatted = (tagName, text) => {
      const formattedElement = document.createElement(tagName);
      formattedElement.textContent = text;
      fragment.append(formattedElement);
    };

    while (cursor < source.length) {
      const markerIndex = source.slice(cursor).search(/[*`]/);
      if (markerIndex === -1) {
        appendText(source.slice(cursor));
        break;
      }

      const markerPosition = cursor + markerIndex;
      appendText(source.slice(cursor, markerPosition));
      cursor = markerPosition;
      const lineEnd = source.indexOf('\n', cursor);
      const scopeEnd = lineEnd === -1 ? source.length : lineEnd;

      if (source.startsWith('**', cursor)) {
        const closingIndex = source.indexOf('**', cursor + 2);
        if (closingIndex > cursor + 2 && closingIndex < scopeEnd) {
          appendFormatted('strong', source.slice(cursor + 2, closingIndex));
          cursor = closingIndex + 2;
        } else if (streaming && lineEnd === -1) {
          const partialText = source.slice(cursor + 2);
          const visiblePartialText = partialText.endsWith('*') ? partialText.slice(0, -1) : partialText;
          if (visiblePartialText) appendFormatted('strong', visiblePartialText);
          break;
        } else {
          appendText('**');
          cursor += 2;
        }
        continue;
      }

      const marker = source[cursor];
      const closingIndex = source.indexOf(marker, cursor + 1);
      if (closingIndex > cursor + 1 && closingIndex < scopeEnd) {
        appendFormatted(marker === '*' ? 'em' : 'code', source.slice(cursor + 1, closingIndex));
        cursor = closingIndex + 1;
      } else if (streaming && lineEnd === -1) {
        if (cursor + 1 < source.length) {
          appendFormatted(marker === '*' ? 'em' : 'code', source.slice(cursor + 1));
        }
        break;
      } else {
        appendText(marker);
        cursor += 1;
      }
    }

    element.replaceChildren(fragment);
  };
  document.querySelectorAll('.tutor-message.assistant p').forEach((element) => renderTutorMarkdown(element));

  startAuthTypewriter();
  initializePasswordVisibility();

  document.querySelectorAll('[data-school-class-picker]').forEach((picker) => {
    if (picker.dataset.registrationPickerInitialized === 'true') return;
    const schoolSelect = picker.querySelector('[data-school-select]');
    const classSelect = picker.querySelector('[data-class-select]');
    const optionsUrl = picker.dataset.optionsUrl;
    if (!schoolSelect || !classSelect || !optionsUrl) return;
    picker.dataset.registrationPickerInitialized = 'true';

    let availableClasses = Array.from(classSelect.options)
      .filter((option) => option.dataset.schoolId)
      .map((option) => ({
        id: option.value,
        schoolId: option.dataset.schoolId,
        name: option.textContent,
      }));
    const schoolLabel = (school) => school.admin_name || school.name;

    const updateClassOptions = (resetSelection = false) => {
      const schoolId = schoolSelect.value;
      const selectedClassId = resetSelection ? '' : classSelect.value;
      const schoolClasses = availableClasses.filter((schoolClass) => schoolClass.schoolId === schoolId);
      const placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.textContent = schoolId
        ? (schoolClasses.length ? 'Pilih kelas' : 'Belum ada kelas aktif')
        : 'Pilih sekolah terlebih dahulu';
      classSelect.replaceChildren(placeholder);

      schoolClasses.forEach((schoolClass) => {
        const option = document.createElement('option');
        option.value = schoolClass.id;
        option.textContent = schoolClass.name;
        option.dataset.schoolId = schoolClass.schoolId;
        classSelect.append(option);
      });

      classSelect.value = schoolClasses.some((schoolClass) => schoolClass.id === selectedClassId)
        ? selectedClassId
        : '';
      classSelect.disabled = schoolId === '' || schoolClasses.length === 0;
    };

    schoolSelect.addEventListener('change', () => updateClassOptions(true));
    updateClassOptions();

    const refreshSchoolOptions = async () => {
      if (picker.contains(document.activeElement) ||
          picker.querySelector('.custom-select-trigger[aria-expanded="true"]')) return;
      try {
        const requestUrl = new URL(optionsUrl, window.location.href);
        requestUrl.searchParams.set('_', String(Date.now()));
        const response = await fetch(requestUrl, {
          cache: 'no-store',
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
        });
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        const data = await response.json();
        if (!Array.isArray(data.schools) || !Array.isArray(data.classes)) {
          throw new Error('Respons daftar sekolah dan kelas tidak valid.');
        }

        const selectedSchoolId = schoolSelect.value;
        const schoolPlaceholder = document.createElement('option');
        schoolPlaceholder.value = '';
        schoolPlaceholder.textContent = 'Pilih sekolah';
        schoolSelect.replaceChildren(schoolPlaceholder);
        data.schools.forEach((school) => {
          const option = document.createElement('option');
          option.value = String(school.id);
          option.textContent = schoolLabel(school);
          option.dataset.adminName = school.admin_name || '';
          schoolSelect.append(option);
        });
        schoolSelect.value = data.schools.some((school) => String(school.id) === selectedSchoolId)
          ? selectedSchoolId
          : '';

        availableClasses = data.classes.map((schoolClass) => ({
          id: String(schoolClass.id),
          schoolId: String(schoolClass.school_id),
          name: schoolClass.name,
        }));
        updateClassOptions();
      } catch (error) {
        console.error('Daftar sekolah dan kelas gagal diperbarui.', error);
      }
    };

    picker.addEventListener('focusout', () => {
      window.setTimeout(refreshSchoolOptions, 0);
    });
    refreshSchoolOptions();
    window.setInterval(refreshSchoolOptions, 20000);
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') refreshSchoolOptions();
    });
  });

  let activeCustomSelect = null;
  window.__csCloseActiveCustomSelect = () => {
    if (activeCustomSelect) activeCustomSelect.close(false);
  };
  document.addEventListener('pointerdown', (event) => {
    if (!activeCustomSelect ||
        activeCustomSelect.wrapper.contains(event.target) ||
        activeCustomSelect.menu.contains(event.target)) return;
    activeCustomSelect.close(false);
  });
  window.addEventListener('scroll', () => activeCustomSelect?.position(), true);
  window.addEventListener('resize', () => activeCustomSelect?.position());
  if (window.visualViewport) {
    window.visualViewport.addEventListener('scroll', () => activeCustomSelect?.position());
    window.visualViewport.addEventListener('resize', () => activeCustomSelect?.position());
  }

  const initializeCustomSelect = (select, index) => {
    const isTutor = Boolean(select.closest('.tutor-course-picker'));
    const isSchoolClass = select.matches('[data-school-select], [data-class-select]');
    const variantClass = isTutor ? 'tutor-course-select' : isSchoolClass ? 'class-choice-select' : 'admin-package-select';
    const label = isTutor ? 'Pilih kursus' : select.dataset.customSelectLabel || 'Pilih opsi';
    const wrapper = document.createElement('span');
    wrapper.className = `custom-select ${variantClass}`;

    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = `custom-select-trigger ${variantClass}-trigger`;
    trigger.setAttribute('role', 'combobox');
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.setAttribute('aria-expanded', 'false');
    trigger.setAttribute('aria-label', label);

    const triggerCopy = document.createElement('span');
    triggerCopy.className = isTutor ? 'tutor-course-select-copy' : 'custom-select-copy';
    const selectedTitle = document.createElement(isTutor ? 'strong' : 'span');
    triggerCopy.append(selectedTitle);
    let selectedStatus = null;
    if (isTutor) {
      selectedStatus = document.createElement('small');
      triggerCopy.append(selectedStatus);
    }

    const chevron = document.createElement('span');
    chevron.className = `custom-select-chevron${isTutor ? ' tutor-course-select-chevron' : ''}`;
    chevron.setAttribute('aria-hidden', 'true');
    trigger.append(triggerCopy, chevron);

    const menu = document.createElement('div');
    menu.id = `${select.id || select.name || 'custom-select'}-options-${index + 1}`;
    menu.className = `custom-select-menu${isTutor ? ' tutor-course-select-menu' : ''}`;
    menu.setAttribute('role', 'listbox');
    menu.setAttribute('aria-label', `Daftar opsi ${label.toLowerCase()}`);
    menu.hidden = true;
    trigger.setAttribute('aria-controls', menu.id);
    document.body.append(menu);

    let optionButtons = [];
    let typeahead = '';
    let typeaheadTimer = 0;
    const isRequired = select.required;
    let error = null;
    if (isRequired) {
      select.required = false;
      trigger.setAttribute('aria-required', 'true');
      error = document.createElement('span');
      error.className = 'custom-select-error';
      error.id = `${menu.id}-error`;
      error.setAttribute('role', 'alert');
      error.hidden = true;
      trigger.setAttribute('aria-describedby', error.id);
    }

    const clearError = () => {
      if (!error) return;
      error.hidden = true;
      trigger.removeAttribute('aria-invalid');
    };

    const closeMenu = (restoreFocus) => {
      menu.hidden = true;
      trigger.setAttribute('aria-expanded', 'false');
      if (activeCustomSelect && activeCustomSelect.menu === menu) activeCustomSelect = null;
      if (restoreFocus) trigger.focus();
    };

    const positionMenu = () => {
      if (menu.hidden) return;
      const rect = trigger.getBoundingClientRect();
      const viewportWidth = document.documentElement.clientWidth;
      const viewportHeight = window.visualViewport ? window.visualViewport.height : window.innerHeight;
      if (rect.bottom < 0 || rect.top > viewportHeight) {
        closeMenu(false);
        return;
      }
      const gap = 7;
      const width = Math.min(rect.width, Math.max(0, viewportWidth - 24));
      const left = Math.max(12, Math.min(rect.left, viewportWidth - width - 12));
      const spaceBelow = Math.max(0, viewportHeight - rect.bottom - gap - 8);
      const spaceAbove = Math.max(0, rect.top - gap - 8);
      const openAbove = !isTutor &&
        spaceBelow < Math.min(menu.scrollHeight, 220) &&
        spaceAbove > spaceBelow;
      const availableHeight = openAbove ? spaceAbove : spaceBelow;
      const maxHeight = Math.min(280, availableHeight);
      menu.style.left = `${left}px`;
      menu.style.width = `${width}px`;
      menu.style.maxHeight = `${maxHeight}px`;
      const visibleHeight = Math.min(menu.scrollHeight, maxHeight);
      const top = openAbove
        ? Math.max(8, rect.top - visibleHeight - gap)
        : Math.min(rect.bottom + gap, viewportHeight - visibleHeight - 8);
      menu.style.top = `${top}px`;
    };

    const controller = { wrapper, menu, close: closeMenu, position: positionMenu };
    const openMenu = (indexToFocus) => {
      if (select.disabled || !optionButtons.length) return;
      if (activeCustomSelect && activeCustomSelect !== controller) activeCustomSelect.close(false);
      menu.hidden = false;
      trigger.setAttribute('aria-expanded', 'true');
      activeCustomSelect = controller;
      positionMenu();
      const selectedIndex = indexToFocus === undefined ? select.selectedIndex : indexToFocus;
      const focusIndex = Math.max(0, Math.min(selectedIndex, optionButtons.length - 1));
      optionButtons[focusIndex]?.focus();
    };

    const getOptionTitle = (option) => isTutor
      ? (option.dataset.courseTitle || option.textContent.replace(/\s+·\s+Ikuti kursus dulu$/, '').trim())
      : option.textContent.trim();

    const syncSelection = () => {
      const selectedOption = select.selectedOptions[0];
      trigger.disabled = select.disabled;
      if (selectedOption) {
        selectedTitle.textContent = getOptionTitle(selectedOption);
        if (selectedStatus) {
          selectedStatus.textContent = selectedOption.dataset.enrolled === 'true'
            ? 'Kursus yang kamu ikuti'
            : 'Belum diikuti';
        }
      }
      optionButtons.forEach((optionButton, optionIndex) => {
        optionButton.setAttribute('aria-selected', String(select.options[optionIndex] === selectedOption));
      });
      if (select.disabled) closeMenu(false);
      if (isRequired && select.value) clearError();
    };

    const focusTabStop = (backwards) => {
      const selector = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
      const tabStops = Array.from(document.querySelectorAll(selector))
        .filter((element) => element !== select && !element.hidden && element.tabIndex >= 0 && element.getClientRects().length);
      const currentIndex = tabStops.indexOf(trigger);
      if (currentIndex < 0 || !tabStops.length) {
        closeMenu(false);
        return;
      }
      const direction = backwards ? -1 : 1;
      const targetIndex = (currentIndex + direction + tabStops.length) % tabStops.length;
      closeMenu(false);
      tabStops[targetIndex].focus();
    };

    const renderOptions = () => {
      optionButtons = [];
      menu.replaceChildren();
      Array.from(select.options).forEach((nativeOption, optionIndex) => {
        const optionButton = document.createElement('button');
        optionButton.type = 'button';
        optionButton.className = `custom-select-option${isTutor ? ' tutor-course-select-option' : ''}${nativeOption.value === '' ? ' is-placeholder' : ''}`;
        optionButton.setAttribute('role', 'option');
        optionButton.setAttribute('aria-selected', 'false');
        optionButton.tabIndex = -1;
        optionButton.disabled = nativeOption.disabled;
        optionButton.dataset.searchText = getOptionTitle(nativeOption).toLocaleLowerCase();

        const optionTitle = document.createElement('span');
        optionTitle.className = isTutor ? 'tutor-course-select-option-title' : 'custom-select-option-title';
        optionTitle.textContent = getOptionTitle(nativeOption);
        optionButton.append(optionTitle);

        if (isTutor) {
          const optionStatus = document.createElement('small');
          optionStatus.className = 'tutor-course-select-option-status';
          const enrolled = nativeOption.dataset.enrolled === 'true';
          optionStatus.textContent = enrolled ? 'Sudah diikuti' : 'Ikuti kursus dulu';
          if (!enrolled) optionStatus.classList.add('is-not-enrolled');
          optionButton.append(optionStatus);
        }

        optionButton.addEventListener('click', () => {
          if (optionButton.disabled) return;
          select.value = nativeOption.value;
          select.dispatchEvent(new Event('input', { bubbles: true }));
          select.dispatchEvent(new Event('change', { bubbles: true }));
          syncSelection();
          closeMenu(true);
        });
        optionButton.addEventListener('keydown', (event) => {
          const optionIndexNow = optionButtons.indexOf(optionButton);
          if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const direction = event.key === 'ArrowDown' ? 1 : -1;
            const nextIndex = (optionIndexNow + direction + optionButtons.length) % optionButtons.length;
            optionButtons[nextIndex]?.focus();
          } else if (event.key === 'Home') {
            event.preventDefault();
            optionButtons[0]?.focus();
          } else if (event.key === 'End') {
            event.preventDefault();
            optionButtons[optionButtons.length - 1]?.focus();
          } else if (event.key === 'Escape') {
            event.preventDefault();
            closeMenu(true);
          } else if (event.key === 'Tab') {
            event.preventDefault();
            focusTabStop(event.shiftKey);
          } else if (event.key.length === 1 && event.key.trim() !== '' &&
              !event.altKey && !event.ctrlKey && !event.metaKey) {
            event.preventDefault();
            typeahead += event.key.toLocaleLowerCase();
            window.clearTimeout(typeaheadTimer);
            typeaheadTimer = window.setTimeout(() => { typeahead = ''; }, 700);
            const match = optionButtons.find((button) =>
              !button.disabled && button.dataset.searchText.startsWith(typeahead));
            match?.focus();
          }
        });
        menu.append(optionButton);
        optionButtons.push(optionButton);
      });
      syncSelection();
    };

    trigger.addEventListener('click', () => {
      if (menu.hidden) openMenu();
      else closeMenu(false);
    });
    trigger.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        openMenu(select.selectedIndex);
      } else if (event.key === 'Home') {
        event.preventDefault();
        openMenu(0);
      } else if (event.key === 'End') {
        event.preventDefault();
        openMenu(optionButtons.length - 1);
      }
    });
    trigger.addEventListener('focusout', () => {
      window.setTimeout(() => {
        if (document.activeElement !== trigger && !menu.contains(document.activeElement)) closeMenu(false);
      }, 0);
    });
    menu.addEventListener('focusout', () => {
      window.setTimeout(() => {
        if (document.activeElement !== trigger && !menu.contains(document.activeElement)) closeMenu(false);
      }, 0);
    });

    select.addEventListener('change', syncSelection);
    if (isRequired && select.form) {
      error.textContent = `Pilih ${label.toLowerCase()} terlebih dahulu.`;
      select.form.addEventListener('submit', (event) => {
        if (select.disabled || select.value) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        error.hidden = false;
        trigger.setAttribute('aria-invalid', 'true');
        openMenu();
        trigger.focus();
      });
    }

    const observer = new MutationObserver(renderOptions);
    observer.observe(select, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled', 'selected'] });
    select.hidden = true;
    select.before(wrapper);
    wrapper.append(trigger, select);
    if (error) wrapper.append(error);
    renderOptions();
  };

  window.__csInitializeCustomSelect = initializeCustomSelect;
  document.querySelectorAll('.tutor-course-picker select[name="course_id"], select[data-custom-select]')
    .forEach(initializeCustomSelect);

  const avatarForm = document.querySelector('.profile-avatar-form');
  const avatarInput = avatarForm?.querySelector('input[type="file"]');
  const avatarButton = avatarForm?.querySelector('.profile-avatar-change');
  if (avatarForm && avatarInput && avatarButton) {
    avatarButton.addEventListener('click', () => avatarInput.click());
    avatarInput.addEventListener('change', () => {
      const file = avatarInput.files?.[0];
      if (!file) return;
      avatarButton.disabled = true;
      avatarButton.textContent = '…';

      // Konversi ke Base64 agar tidak diblokir OpenResty/WAF pada hosting gratis
      const reader = new FileReader();
      reader.onload = function(e) {
        let base64Input = avatarForm.querySelector('input[name="avatar_base64"]');
        if (!base64Input) {
          base64Input = document.createElement('input');
          base64Input.type = 'hidden';
          base64Input.name = 'avatar_base64';
          avatarForm.appendChild(base64Input);
        }
        base64Input.value = e.target.result;
        avatarForm.removeAttribute('enctype');
        avatarInput.disabled = true;
        avatarForm.submit();
      };
      reader.onerror = function() {
        avatarForm.requestSubmit();
      };
      reader.readAsDataURL(file);
    });
  }

  const toggle = document.getElementById('menuToggle');
  const sidebar = document.getElementById('sidebar');
  if (toggle && sidebar) {
    toggle.addEventListener('click', () => sidebar.classList.toggle('open'));
    document.addEventListener('click', (event) => {
      if (window.innerWidth <= 760 && sidebar.classList.contains('open') &&
          !sidebar.contains(event.target) && !toggle.contains(event.target)) {
        sidebar.classList.remove('open');
      }
    });
  }

  const notificationToggle = document.getElementById('notificationToggle');
  const notificationPanel = document.getElementById('notificationPanel');
  const notificationWrap = document.getElementById('notificationWrap');
  if (notificationToggle && notificationPanel && notificationWrap) {
    const setNotificationsOpen = (isOpen) => {
      notificationPanel.hidden = !isOpen;
      notificationToggle.setAttribute('aria-expanded', String(isOpen));
    };
    notificationToggle.addEventListener('click', () => {
      setNotificationsOpen(notificationPanel.hidden);
    });
    document.addEventListener('click', (event) => {
      if (!notificationWrap.contains(event.target)) setNotificationsOpen(false);
    });
    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        setNotificationsOpen(false);
        notificationToggle.focus();
      }
    });
  }

  document.querySelectorAll('[data-no-copy]').forEach((example) => {
    example.addEventListener('copy', (event) => event.preventDefault());
    example.addEventListener('cut', (event) => event.preventDefault());
    example.addEventListener('contextmenu', (event) => event.preventDefault());
    example.addEventListener('dragstart', (event) => event.preventDefault());
    example.addEventListener('keydown', (event) => {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'c') event.preventDefault();
    });
  });
  document.addEventListener('copy', (event) => {
    const selectedNode = window.getSelection()?.anchorNode;
    if (selectedNode?.parentElement?.closest('[data-no-copy]')) event.preventDefault();
  });

  document.querySelectorAll('[data-practice-editor]').forEach((workspace) => {
    const editor = workspace.querySelector('#practiceCode');
    const runButton = workspace.querySelector('[data-run-practice]') || document.createElement('button');
    const output = workspace.querySelector('[data-practice-output]') || document.createElement('pre');
    const status = workspace.querySelector('[data-practice-status]');
    if (!editor || !output || !status) return;

    let activeFrame = null;
    let activeWorker = null;
    let runTimeout = 0;
    let activityTimeout = 0;
    const setOutput = (text) => { output.textContent = text || '(Tidak ada output)'; };
    editor.addEventListener('keydown', (event) => {
      if (event.key === 'Tab' && !editor.disabled) {
        event.preventDefault();
        editor.setRangeText('    ', editor.selectionStart, editor.selectionEnd, 'end');
      }
    });
    const finishRun = (message) => {
      window.clearTimeout(runTimeout);
      activeWorker?.terminate();
      activeWorker = null;
      runButton.disabled = false;
      runButton.textContent = 'Jalankan kode';
      status.textContent = message;
    };
    const trackActivity = async () => {
      const form = workspace.closest('form');
      const csrfToken = form?.querySelector('[name="csrf_token"]')?.value;
      const courseId = form?.querySelector('[name="course_id"]')?.value;
      const lessonId = form?.querySelector('[name="lesson_id"]')?.value;
      if (!csrfToken || !courseId || !lessonId) return;
      const body = new URLSearchParams({
        csrf_token: csrfToken,
        action: 'learning_heartbeat',
        course_id: courseId,
        lesson_id: lessonId,
      });
      try {
        const response = await fetch(window.location.href, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
          body,
          credentials: 'same-origin',
        });
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        status.textContent = 'Aktivitas praktik tercatat.';
      } catch (error) {
        console.error('Aktivitas belajar gagal diperbarui.', error);
        status.textContent = 'Aktivitas belum tersimpan. Periksa koneksi lalu lanjutkan mengetik.';
      }
    };
    editor.addEventListener('input', () => {
      if (editor.disabled) return;
      window.clearTimeout(activityTimeout);
      activityTimeout = window.setTimeout(trackActivity, 5000);
    });
    const CSS_PREVIEW_BODY = `<header class="site-header"><nav><a href="#">Beranda</a><a href="#">Proyek</a><a href="#">Kontak</a></nav></header><main class="page"><section class="hero"><h1>Portofolio Saya</h1><p>Halo, saya Rani. Ini halaman latihan untuk mencoba CSS kamu.</p><img class="hero-img" alt="Ilustrasi latihan" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='400' height='200'%3E%3Crect width='400' height='200' fill='%2317704f'/%3E%3C/svg%3E"><a class="btn" href="#">Lihat proyek</a></section><section class="cards"><article class="card"><h2>Website Portofolio</h2><p>Kategori: Website</p></article><article class="card"><h2>Daftar Belajar</h2><p>Kategori: Aplikasi</p></article></section><section class="tahap-list">${Array.from({ length: 20 }, (_, i) => `<div class="tahap-${i + 1}">Tahap ${i + 1}</div>`).join('')}</section><ul class="daftar"><li>Satu</li><li>Dua</li><li>Tiga</li></ul><form class="kontak"><label>Email <input type="email" value="rani@example.com"></label><button type="button">Kirim</button></form></main><footer class="site-footer"><p>© 2026 Rani · Website latihan</p></footer>`;
    const CSS_PREVIEW_BASE = '*,*::before,*::after{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;line-height:1.5;color:#1d2a22;background:#ffffff}img{max-width:100%}';
    const buildCssPreview = (css) => `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:"><style>${CSS_PREVIEW_BASE}</style><style id="student-css">${css.replace(/<\/style/gi, '')}</style></head><body>${CSS_PREVIEW_BODY}</body></html>`;
    const cssMissingSelectors = (css) => {
      const clean = css.replace(/\/\*[\s\S]*?\*\//g, '');
      const found = [];
      clean.replace(/([^{}]+)\{/g, (match, selectorText) => {
        selectorText.split(',').forEach((part) => {
          const sel = part.trim().replace(/::?(hover|focus|focus-visible|focus-within|active|visited|before|after|placeholder)\b/g, '').trim();
          if (sel && !sel.startsWith('@') && !/^\d/.test(sel) && !/^(from|to)$/.test(sel) && !/%$/.test(sel)) found.push(sel);
        });
        return match;
      });
      const doc = new DOMParser().parseFromString(`<body>${CSS_PREVIEW_BODY}</body>`, 'text/html');
      return [...new Set(found)].filter((sel) => {
        try { return !doc.querySelector(sel); } catch (error) { return false; }
      });
    };
    const renderCssHints = (css) => {
      let hint = workspace.querySelector('.practice-hints');
      if (!hint) {
        hint = document.createElement('p');
        hint.className = 'practice-hints';
        workspace.append(hint);
      }
      const missing = cssMissingSelectors(css);
      hint.textContent = missing.length
        ? `Selector ini belum menemukan elemen di pratinjau: ${missing.slice(0, 6).join(', ')}. Pastikan nama kelas atau elemennya sama dengan yang ada di pratinjau.`
        : 'Semua selector kamu menemukan elemen di pratinjau.';
      hint.dataset.state = missing.length ? 'warn' : 'ok';
    };
    const CSS_STAGE_TARGETS = {
      1: [
        { sel: '.tahap-1', prop: 'color', value: 'rgb(23, 107, 82)', label: 'Elemen .tahap-1 berwarna hijau tua (#176b52)' },
        { sel: '.card', prop: 'paddingTop', value: '16px', label: 'Kartu .card punya padding atas 16px' },
      ],
      2: [
        { sel: '.tahap-2', prop: 'color', value: 'rgb(255, 0, 0)', label: '.tahap-2 berwarna merah' },
        { sel: '.tahap-2', prop: 'fontWeight', value: '700', label: '.tahap-2 bertulisan tebal' },
      ],
      3: [
        { sel: '.tahap-3', prop: 'paddingLeft', value: '12px', label: '.tahap-3 punya padding kiri 12px' },
        { sel: '.tahap-3', prop: 'marginBottom', value: '8px', label: '.tahap-3 punya jarak bawah 8px' },
      ],
      4: [
        { sel: '.daftar', prop: 'display', value: 'flex', label: 'Daftar .daftar memakai flex' },
        { sel: '.daftar', prop: 'columnGap', value: '12px', label: 'Jarak antar item .daftar 12px' },
      ],
      5: [
        { sel: '.cards', prop: 'display', value: 'grid', label: '.cards memakai grid' },
        { sel: '.cards', custom: (style) => style.gridTemplateColumns.trim().split(/\s+/).length >= 2, label: '.cards punya minimal 2 kolom' },
      ],
      6: [
        { sel: '.btn', prop: 'borderTopLeftRadius', value: '6px', label: 'Tombol .btn punya sudut 6px' },
        { sel: '.kontak input', prop: 'paddingLeft', value: '8px', label: 'Input email punya padding kiri 8px' },
      ],
      7: [
        { sel: '.cards > .card', prop: 'borderTopLeftRadius', value: '12px', label: 'Kartu di dalam .cards punya sudut 12px' },
        { sel: '.hero p + .btn', prop: 'display', value: 'inline-block', label: 'Tombol setelah paragraf .hero tampil inline-block' },
      ],
      8: [
        { sel: '.hero h1', prop: 'color', value: 'rgb(30, 64, 175)', label: 'Judul .hero h1 berwarna biru (#1e40af)' },
        { sel: '.daftar li:nth-child(2)', prop: 'fontWeight', value: '700', label: 'Item kedua daftar bertulisan tebal' },
      ],
      9: [
        { sel: '.hero', prop: 'paddingTop', value: '1.5rem', label: '.hero punya padding atas 1.5rem (24px)' },
        { sel: '.hero-img', prop: 'maxWidth', value: '100%', label: 'Gambar .hero-img tidak lebih lebar dari wadahnya' },
      ],
      10: [
        { sel: 'html', custom: (style) => style.getPropertyValue('--warna-tahap').trim() !== '', label: 'Variabel --warna-tahap sudah didefinisikan' },
        { sel: '.tahap-10', prop: 'color', value: 'rgb(23, 107, 82)', label: '.tahap-10 memakai warna hijau tua (#176b52)' },
      ],
      11: [
        { sel: '.site-header', prop: 'position', value: 'sticky', label: 'Header .site-header menempel saat digulir (sticky)' },
        { sel: '.tahap-11', prop: 'position', value: 'relative', label: '.tahap-11 memakai position relative' },
      ],
      12: [
        { sel: '.site-header nav', prop: 'display', value: 'flex', label: 'Navigasi header memakai flex' },
        { sel: '.site-header nav', prop: 'columnGap', value: '16px', label: 'Jarak antar menu navigasi 16px' },
      ],
      13: [
        { sel: '.tahap-list', prop: 'display', value: 'grid', label: '.tahap-list memakai grid' },
        { sel: '.tahap-list', custom: (style) => style.gridTemplateColumns.trim().split(/\s+/).length >= 3, label: '.tahap-list punya minimal 3 kolom' },
      ],
      14: [
        { sel: '.page', prop: 'maxWidth', value: '1100px', label: 'Lebar .page dibatasi 1100px' },
        { sel: '.tahap-14', prop: 'textAlign', value: 'center', label: '.tahap-14 rata tengah' },
      ],
      15: [
        { sel: '.hero-img', prop: 'height', value: 'auto', label: 'Tinggi .hero-img mengikuti rasio gambar (auto)' },
        { sel: '.hero-img', prop: 'maxWidth', value: '100%', label: 'Gambar .hero-img tidak meluber' },
      ],
      16: [
        { sel: '.card:first-child', custom: (style) => parseFloat(style.borderLeftWidth) > 0 && style.borderLeftStyle !== 'none', label: 'Kartu pertama (:first-child) punya border kiri' },
        { sel: '.daftar li:last-child', prop: 'fontStyle', value: 'italic', label: 'Item terakhir daftar dimiringkan (:last-child)' },
      ],
      17: [
        { sel: '.btn', prop: 'transitionDuration', value: '0.2s', label: 'Tombol .btn punya transisi 0,2 detik' },
        { sel: '.card', prop: 'transitionDuration', value: '0.3s', label: 'Kartu .card punya transisi 0,3 detik' },
      ],
      18: [
        { sel: '.kontak label', prop: 'display', value: 'grid', label: 'Label form .kontak tersusun grid' },
        { sel: '.kontak input', custom: (style) => parseFloat(style.borderTopWidth) > 0 && style.borderTopStyle !== 'none', label: 'Input form punya border' },
      ],
      19: [
        { sel: '.card', prop: 'boxSizing', value: 'border-box', label: 'Kartu .card memakai box-sizing border-box' },
        { sel: '.hero', prop: 'overflow', value: 'hidden', label: '.hero memotong isi yang meluber (overflow hidden)' },
      ],
      20: [
        { sel: '.page', prop: 'maxWidth', value: '1100px', label: 'Halaman utama dibatasi lebar 1100px' },
        { sel: '.cards', prop: 'display', value: 'grid', label: 'Kartu proyek tersusun grid' },
      ],
    };
    const cssTargetPasses = (doc, target) => {
      const view = doc.defaultView;
      const el = doc.querySelector(target.sel);
      if (!el) return false;
      if (target.custom) return Boolean(target.custom(view.getComputedStyle(el)));
      const probe = doc.createElement('div');
      probe.style[target.prop] = target.value;
      doc.body.appendChild(probe);
      const expected = view.getComputedStyle(probe)[target.prop];
      const actual = view.getComputedStyle(el)[target.prop];
      probe.remove();
      return expected !== '' && expected === actual;
    };
    const renderCssChecks = (frame) => {
      const stage = Number(workspace.dataset.stage || 0);
      const targets = CSS_STAGE_TARGETS[stage] || [];
      let list = workspace.querySelector('.practice-checks');
      if (!targets.length) {
        list?.remove();
        return;
      }
      const doc = frame.contentDocument;
      if (!doc) return;
      if (!list) {
        list = document.createElement('ul');
        list.className = 'practice-checks';
        list.setAttribute('aria-live', 'polite');
        workspace.append(list);
      }
      const results = targets.map((target) => ({ label: target.label, ok: cssTargetPasses(doc, target) }));
      list.innerHTML = '';
      results.forEach((result) => {
        const item = document.createElement('li');
        item.className = result.ok ? 'is-pass' : 'is-fail';
        item.textContent = `${result.ok ? '✓' : '○'} ${result.label}`;
        list.append(item);
      });
      const done = results.filter((result) => result.ok).length;
      workspace.dataset.checksPassed = done === results.length ? '1' : '0';
      status.textContent = done === results.length
        ? 'Semua target tahap ini sudah terpenuhi. Kirim kode untuk dicatat.'
        : `${done} dari ${results.length} target sudah terpenuhi. Lanjutkan mengubah CSS.`;
    };
    const showPreview = (source, language) => {
      activeFrame?.remove();
      const frame = document.createElement('iframe');
      activeFrame = frame;
      frame.className = 'practice-preview';
      frame.title = `Pratinjau kode ${language}`;
      frame.setAttribute('sandbox', language === 'css' ? 'allow-same-origin' : 'allow-scripts');
      frame.setAttribute('referrerpolicy', 'no-referrer');
      output.hidden = language === 'html' || language === 'css';
      if (language === 'html') {
        frame.srcdoc = `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data: blob:; form-action 'none'"></head><body>${source}</body></html>`;
      } else if (language === 'css') {
        frame.srcdoc = buildCssPreview(source);
        renderCssHints(source);
        frame.addEventListener('load', () => renderCssChecks(frame));
      } else {
        const encodedJavaScript = encodeURIComponent(source);
        frame.srcdoc = `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'unsafe-inline' 'unsafe-eval'; connect-src 'none'; form-action 'none'"></head><body><p>JavaScript dijalankan di iframe terisolasi.</p><script>(()=>{const send=(text)=>parent.postMessage({type:'codemif-practice-output',text},'*');const originalLog=console.log.bind(console);console.log=(...values)=>{const text=values.map(value=>{if(typeof value==='string')return value;try{return JSON.stringify(value)}catch{return String(value)}}).join(' ');send(text);originalLog(...values)};try{new Function(decodeURIComponent("${encodedJavaScript}"))()}catch(error){send('Error: '+error.message)}})()</script></body></html>`;
      }
      frame.style.display = 'none';
      workspace.append(frame);
    };
    const showGeneratedHtml = (source) => {
      if (!/^<(?:!doctype\s+html|html|main|header|section)\b/i.test(source.trim())) return;
      activeFrame?.remove();
      const frame = document.createElement('iframe');
      activeFrame = frame;
      frame.className = 'practice-preview';
      frame.title = 'Pratinjau HTML yang dibuat Python';
      frame.setAttribute('sandbox', '');
      frame.setAttribute('referrerpolicy', 'no-referrer');
      frame.srcdoc = `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:"></head><body>${source}</body></html>`;
      workspace.append(frame);
    };

    const cmEditor = workspace.querySelector('.CodeMirror')?.CodeMirror || null;
    const readCode = () => (cmEditor ? cmEditor.getValue() : editor.value);
    const initialCode = readCode();
    const workspaceLanguage = () => (workspace.dataset.language || '').toLowerCase();
    const isLivePreview = () => ['css', 'html'].includes(workspaceLanguage());
    let liveTimer = 0;
    const explainPanel = document.createElement('div');
    explainPanel.className = 'practice-explain';
    const EXPLAIN_CSS_PROPS = {
      'color': ['Mengubah warna teks.', 'Membuat teks menonjol atau sesuai tema.'],
      'background': ['Mengatur latar belakang elemen.', 'Kartu, tombol, dan bagian halaman yang berbeda warna.'],
      'background-color': ['Mengubah warna latar belakang.', 'Memberi warna pada kotak atau bagian halaman.'],
      'font-size': ['Mengatur ukuran huruf.', 'Judul dan teks isi dengan hierarki yang jelas.'],
      'font-weight': ['Mengatur ketebalan huruf (400 normal, 700 tebal).', 'Menekankan judul atau label.'],
      'font-family': ['Memilih jenis huruf.', 'Menjaga tipografi tetap konsisten.'],
      'font-style': ['Mengatur huruf miring (italic) atau normal.', 'Menandai kutipan atau penekanan.'],
      'line-height': ['Jarak antar baris teks.', 'Membuat paragraf panjang nyaman dibaca.'],
      'letter-spacing': ['Jarak antar huruf.', 'Judul huruf kapital yang lebih lega.'],
      'text-align': ['Mengatur rata kiri, tengah, atau kanan.', 'Judul di tengah dan paragraf rata kiri.'],
      'text-decoration': ['Garis bawah atau coretan pada teks.', 'Menghapus garis bawah default pada link.'],
      'margin': ['Jarak di luar kotak elemen.', 'Memberi ruang antar komponen.'],
      'padding': ['Jarak di dalam kotak, antara tepi dan isinya.', 'Membuat tombol dan kartu lebih lega.'],
      'border': ['Garis di tepi kotak.', 'Memisahkan kartu atau input.'],
      'border-radius': ['Membulatkan sudut kotak.', 'Kartu, tombol, dan gambar yang lebih ramah.'],
      'box-sizing': ['Menentukan apakah padding dan border ikut dihitung dalam lebar.', 'Ukuran kotak yang mudah diprediksi.'],
      'width': ['Lebar elemen.', 'Mengatur ukuran komponen.'],
      'height': ['Tinggi elemen.', 'Mengatur ukuran komponen.'],
      'max-width': ['Batas lebar maksimum.', 'Halaman tidak terlalu lebar di layar besar.'],
      'min-width': ['Batas lebar minimum.', 'Komponen tetap terbaca di layar kecil.'],
      'display': ['Cara elemen ditampilkan (block, inline, flex, grid, none).', 'Memilih layout dasar elemen.'],
      'position': ['Mengatur cara elemen diposisikan (relative, absolute, fixed, sticky).', 'Header yang menempel atau badge di pojok.'],
      'top': ['Jarak dari tepi atas acuan posisi.', 'Menempatkan elemen di posisi tertentu.'],
      'left': ['Jarak dari tepi kiri acuan posisi.', 'Menempatkan elemen di posisi tertentu.'],
      'right': ['Jarak dari tepi kanan acuan posisi.', 'Menempatkan elemen di posisi tertentu.'],
      'bottom': ['Jarak dari tepi bawah acuan posisi.', 'Menempatkan elemen di posisi tertentu.'],
      'z-index': ['Urutan tumpukan elemen.', 'Menampilkan modal atau header di atas konten.'],
      'flex-direction': ['Arah susunan item flex (row atau column).', 'Navigasi horizontal atau daftar vertikal.'],
      'flex-wrap': ['Item turun ke baris berikutnya saat ruang sempit.', 'Menu dan kartu yang responsif.'],
      'justify-content': ['Menyebar item di sepanjang sumbu utama.', 'Menata menu atau tombol.'],
      'align-items': ['Posisi item di sumbu silang.', 'Menyejajarkan ikon dan teks.'],
      'gap': ['Jarak antar item flex atau grid.', 'Jarak rapi tanpa margin manual.'],
      'column-gap': ['Jarak antar kolom flex atau grid.', 'Jarak rapi antar item sejajar.'],
      'row-gap': ['Jarak antar baris grid.', 'Jarak rapi antar kartu bertumpuk.'],
      'grid-template-columns': ['Membuat kolom pada grid.', 'Layout kartu, dashboard, dan galeri.'],
      'grid-template-rows': ['Membuat baris pada grid.', 'Layout dua dimensi.'],
      'object-fit': ['Cara gambar mengisi wadahnya.', 'Foto yang tetap rapi dalam kotak.'],
      'overflow': ['Cara isi yang keluar dari kotak ditangani.', 'Memotong atau menggulir isi.'],
      'opacity': ['Transparansi elemen.', 'Efek memudar atau lapisan overlay.'],
      'box-shadow': ['Bayangan di sekitar kotak.', 'Kartu yang terlihat terangkat.'],
      'cursor': ['Bentuk kursor saat di atas elemen.', 'Menandai tombol yang bisa diklik.'],
      'transition': ['Animasi halus saat properti berubah.', 'Efek hover yang nyaman.'],
      'transform': ['Mengubah bentuk atau posisi visual (translate, scale, rotate).', 'Efek geser atau perbesar.'],
      'animation': ['Animasi berulang atau bertahap.', 'Indikator loading atau efek masuk.'],
      'outline': ['Garis fokus di sekitar elemen.', 'Penanda elemen yang dipilih lewat keyboard.'],
      'content': ['Isi teks pada pseudo-element ::before atau ::after.', 'Ikon atau label tambahan tanpa menambah HTML.'],
      'filter': ['Efek visual seperti blur atau grayscale.', 'Gambar yang diberi efek.'],
      'visibility': ['Menyembunyikan elemen tetapi tetap memakan tempat.', 'Menyembunyikan tanpa menggeser layout.'],
      'list-style': ['Gaya bullet pada daftar.', 'Daftar tanpa bullet atau bullet kustom.'],
      'white-space': ['Cara spasi dan baris baru ditangani.', 'Teks yang tidak boleh turun baris.'],
      'aspect-ratio': ['Rasio lebar dan tinggi.', 'Gambar atau video dengan proporsi tetap.'],
      'text-transform': ['Mengubah huruf menjadi kapital atau huruf kecil.', 'Label yang seragam.'],
      'vertical-align': ['Posisi vertikal elemen inline.', 'Menyejajarkan ikon dengan teks.'],
    };
    const EXPLAIN_HTML_TAGS = {
      'html': ['Akar dokumen HTML.', 'Pembungkus seluruh halaman.'],
      'head': ['Informasi halaman yang tidak tampil langsung.', 'Judul, metadata, dan pengaturan.'],
      'meta': ['Metadata halaman, misalnya karakter dan lebar layar.', 'Mendukung tampilan di HP.'],
      'title': ['Judul halaman di tab browser.', 'Membantu pencarian dan navigasi.'],
      'body': ['Isi halaman yang tampil.', 'Wadah semua konten.'],
      'header': ['Bagian kepala halaman atau kartu.', 'Judul dan menu di bagian atas.'],
      'nav': ['Kumpulan tautan navigasi.', 'Menu situs.'],
      'main': ['Konten utama halaman.', 'Area isi yang paling penting.'],
      'section': ['Bagian tematik dari halaman.', 'Memisahkan bagian konten.'],
      'article': ['Konten mandiri, misalnya kartu atau artikel.', 'Kartu proyek atau posting.'],
      'aside': ['Konten pendukung di samping.', 'Sidebar atau catatan.'],
      'footer': ['Bagian kaki halaman.', 'Hak cipta dan tautan tambahan.'],
      'div': ['Kotak pembungkus tanpa makna khusus.', 'Mengelompokkan elemen untuk di-style.'],
      'span': ['Pembungkus teks sebaris.', 'Memberi style pada sebagian kalimat.'],
      'p': ['Paragraf teks.', 'Isi tulisan biasa.'],
      'h1': ['Judul utama halaman.', 'Hanya satu per halaman.'],
      'h2': ['Subjudul tingkat kedua.', 'Membagi bagian konten.'],
      'h3': ['Subjudul tingkat ketiga.', 'Membagi bagian yang lebih kecil.'],
      'a': ['Tautan ke halaman lain.', 'Navigasi ke alamat tujuan.'],
      'img': ['Gambar.', 'Foto, ilustrasi, atau ikon.'],
      'ul': ['Daftar tanpa urutan.', 'Menu atau poin-poin.'],
      'ol': ['Daftar bernomor.', 'Langkah-langkah yang berurutan.'],
      'li': ['Satu item dalam daftar.', 'Isi setiap poin daftar.'],
      'button': ['Tombol yang bisa diklik.', 'Mengirim form atau memicu aksi.'],
      'form': ['Kumpulan input untuk dikirim.', 'Formulir kontak atau login.'],
      'label': ['Nama untuk sebuah input.', 'Membantu pengguna dan pembaca layar.'],
      'input': ['Kolom isian dari pengguna.', 'Teks, email, atau angka.'],
      'select': ['Daftar pilihan dropdown.', 'Memilih satu nilai dari opsi.'],
      'option': ['Satu pilihan dalam select.', 'Isi dropdown.'],
      'textarea': ['Kolom isian teks panjang.', 'Pesan atau komentar.'],
      'table': ['Tabel data.', 'Menampilkan data dalam baris dan kolom.'],
      'tr': ['Baris dalam tabel.', 'Satu baris data.'],
      'td': ['Sel data dalam tabel.', 'Isi satu kolom.'],
      'th': ['Judul kolom dalam tabel.', 'Label untuk data.'],
      'strong': ['Teks penting (tebal).', 'Menekankan kata.'],
      'em': ['Teks dimiringkan untuk penekanan.', 'Menekankan makna kalimat.'],
      'br': ['Pindah baris.', 'Memisahkan baris tanpa paragraf baru.'],
      'link': ['Menghubungkan file seperti CSS.', 'Memuat stylesheet.'],
      'script': ['Kode JavaScript.', 'Membuat halaman interaktif.'],
      'style': ['Aturan CSS langsung di HTML.', 'Gaya tanpa file terpisah.'],
      'small': ['Teks kecil, misalnya catatan.', 'Keterangan tambahan.'],
      'figure': ['Gambar beserta keterangannya.', 'Ilustrasi yang diberi caption.'],
      'figcaption': ['Keterangan untuk figure.', 'Caption gambar.'],
    };
    const EXPLAIN_HTML_ATTRS = {
      'class': 'Nama kelas untuk memilih elemen dengan CSS.',
      'id': 'Nama unik untuk satu elemen.',
      'href': 'Alamat tujuan tautan.',
      'src': 'Sumber file, misalnya gambar.',
      'alt': 'Deskripsi gambar untuk pembaca layar.',
      'type': 'Jenis input atau file.',
      'value': 'Nilai awal sebuah input.',
      'placeholder': 'Teks petunjuk di dalam input.',
      'name': 'Nama input saat data dikirim.',
      'for': 'Menghubungkan label dengan input.',
    };
    const EXPLAIN_JS = [
      [/^\s*(const|let|var)\s/, 'Mendeklarasikan variabel.', 'Menyimpan nilai untuk dipakai ulang.'],
      [/^\s*function\s|=>/, 'Membuat fungsi.', 'Mengelompokkan kode yang bisa dipanggil berulang.'],
      [/\breturn\b/, 'Mengembalikan nilai dari fungsi.', 'Menghasilkan hasil perhitungan.'],
      [/^\s*if\s*\(|\belse\b/, 'Percabangan kondisi.', 'Menentukan alur berdasarkan kondisi.'],
      [/^\s*for\s*\(|^\s*while\s*\(/, 'Perulangan.', 'Mengulang kode untuk setiap item.'],
      [/console\.log\(/, 'Menampilkan nilai di konsol.', 'Melihat hasil saat memeriksa kode.'],
      [/document\.querySelector|getElementById/, 'Mencari elemen HTML.', 'Mengambil elemen untuk diubah.'],
      [/addEventListener/, 'Menjalankan kode saat ada kejadian (klik, input).', 'Membuat halaman interaktif.'],
      [/\[[^\]]*\]/, 'Array: daftar nilai.', 'Menyimpan banyak data dalam satu variabel.'],
      [/\{[^}]*:/, 'Objek: pasangan kunci dan nilai.', 'Menyimpan data yang punya nama.'],
      [/^\s*\/\//, 'Komentar, diabaikan saat program berjalan.', 'Catatan untuk diri sendiri.'],
    ];
    const EXPLAIN_PHP = [
      [/<\?php/, 'Membuka kode PHP di dalam file.', 'Menjalankan logika di server.'],
      [/\?>/, 'Menutup blok PHP.', 'Kembali ke HTML biasa.'],
      [/\becho\b/, 'Menampilkan teks atau nilai ke halaman.', 'Mengisi HTML dengan data.'],
      [/\$[a-zA-Z_]\w*\s*=/, 'Variabel PHP yang diawali $.', 'Menyimpan nilai untuk dipakai ulang.'],
      [/\bfunction\b/, 'Membuat fungsi.', 'Mengelompokkan kode yang bisa dipakai ulang.'],
      [/\bforeach\b/, 'Mengulang setiap item dalam array.', 'Menampilkan daftar data.'],
      [/\bif\s*\(/, 'Percabangan kondisi.', 'Menentukan tampilan berdasarkan kondisi.'],
      [/\barray\s*\(|\[\s*'/, 'Array PHP: daftar atau pasangan kunci-nilai.', 'Menyimpan banyak data.'],
      [/^\s*\/\//, 'Komentar, tidak dijalankan.', 'Catatan untuk diri sendiri.'],
    ];
    const EXPLAIN_PY = [
      [/^\s*def\s/, 'Membuat fungsi.', 'Mengelompokkan kode yang bisa dipakai ulang.'],
      [/\bprint\(/, 'Menampilkan teks atau nilai.', 'Melihat hasil program.'],
      [/^\s*(for|while)\s/, 'Perulangan.', 'Mengulang kode untuk setiap item.'],
      [/^\s*(if|elif|else)\b/, 'Percabangan kondisi.', 'Menentukan alur program.'],
      [/^\s*(import|from)\s/, 'Mengambil modul dari pustaka.', 'Memakai fungsi siap pakai.'],
      [/\breturn\b/, 'Mengembalikan nilai dari fungsi.', 'Menghasilkan hasil perhitungan.'],
      [/\[[^\]]*\]/, 'List: daftar nilai yang berurutan.', 'Menyimpan banyak data.'],
      [/\{[^}]*:/, 'Dictionary: pasangan kunci dan nilai.', 'Menyimpan data yang punya nama.'],
      [/^\s*#/, 'Komentar, diabaikan saat program berjalan.', 'Catatan untuk diri sendiri.'],
    ];
    const explainCodeLines = (language, code) => {
      const rows = [];
      const uses = [];
      const addUse = (text) => { if (text && !uses.includes(text) && uses.length < 5) uses.push(text); };
      code.split('\n').slice(0, 80).forEach((raw) => {
        const line = raw.replace(/\s+$/, '');
        if (!line.trim()) return;
        let note = 'Bagian dari kode contoh di tahap ini.';
        if (language === 'css') {
          const comment = line.trim().startsWith('/*');
          const decl = line.match(/^\s*(--[\w-]+|[a-z-]+)\s*:\s*(.+?);?\s*$/);
          const selector = line.match(/^\s*([^:{}]+)\{\s*/);
          if (comment) {
            note = 'Komentar, diabaikan oleh browser.';
          } else if (line.trim().startsWith('@media')) {
            note = 'Aturan responsif: hanya berlaku saat kondisi layar terpenuhi.';
            addUse('Layout yang menyesuaikan lebar layar.');
          } else if (decl && decl[1].startsWith('--')) {
            note = `Variabel CSS. Dipakai ulang lewat var(${decl[1]}).`;
            addUse('Nilai yang dipakai di banyak tempat.');
          } else if (decl && EXPLAIN_CSS_PROPS[decl[1]]) {
            note = EXPLAIN_CSS_PROPS[decl[1]][0];
            addUse(EXPLAIN_CSS_PROPS[decl[1]][1]);
          } else if (decl) {
            note = `Properti ${decl[1]} mengatur tampilan elemen.`;
          } else if (selector) {
            const sel = selector[1].trim();
            if (sel.startsWith('.')) note = 'Selector kelas: memilih elemen yang punya class ini.';
            else if (sel.startsWith('#')) note = 'Selector id: memilih satu elemen dengan id ini.';
            else if (sel.startsWith(':root')) note = 'Selector :root: nilai di tingkat dokumen.';
            else if (sel.includes(':')) note = 'Selector dengan pseudo-class: berlaku saat kondisi tertentu.';
            else note = `Selector elemen: memilih semua <${sel.split(/[\s>+~]/)[0]}>.`;
            addUse('Menargetkan elemen tertentu tanpa mengubah HTML.');
          } else if (line.trim() === '}') {
            note = 'Akhir blok aturan.';
          }
          if (/\bvar\(/.test(line)) addUse('Memakai nilai dari variabel CSS.');
          if (/\b(clamp|min|max)\(/.test(line)) addUse('Nilai yang menyesuaikan ukuran layar.');
        } else if (language === 'html') {
          const tags = [...line.matchAll(/<\/?([a-zA-Z][\w-]*)/g)].map((m) => m[1].toLowerCase());
          if (tags.length) {
            const first = tags[0];
            if (EXPLAIN_HTML_TAGS[first]) {
              note = EXPLAIN_HTML_TAGS[first][0];
              addUse(EXPLAIN_HTML_TAGS[first][1]);
            } else {
              note = `Elemen <${first}>.`;
            }
          } else if (line.trim().startsWith('<!')) {
            note = 'Deklarasi tipe dokumen: memberi tahu browser versi HTML.';
          } else {
            note = 'Teks yang tampil di halaman.';
          }
          const attrs = [...line.matchAll(/\s([a-zA-Z-]+)=/g)].map((m) => m[1].toLowerCase());
          const attrNote = attrs.map((a) => EXPLAIN_HTML_ATTRS[a]).filter(Boolean)[0];
          if (attrNote) note = `${note} ${attrNote}`;
        } else {
          const rules = language === 'javascript' || language === 'js' ? EXPLAIN_JS : language === 'php' ? EXPLAIN_PHP : EXPLAIN_PY;
          const hit = rules.find(([pattern]) => pattern.test(line));
          if (hit) {
            note = hit[1];
            addUse(hit[2]);
          }
        }
        rows.push([line.trim(), note]);
      });
      if (!uses.length) addUse('Dipakai sebagai dasar pembuatan halaman atau program.');
      return { lines: rows, uses };
    };
    const renderExplain = () => {
      const language = workspaceLanguage();
      explainPanel.innerHTML = '';
      const data = explainCodeLines(language, readCode());
      if (!data.lines.length) {
        const empty = document.createElement('p');
        empty.className = 'explain-empty';
        empty.textContent = 'Kode contoh untuk materi ini belum tersedia.';
        explainPanel.append(empty);
        return;
      }
      const lines = document.createElement('div');
      lines.className = 'explain-lines';
      data.lines.forEach(([code, note]) => {
        const row = document.createElement('div');
        row.className = 'explain-line';
        const codeEl = document.createElement('code');
        codeEl.textContent = code;
        const noteEl = document.createElement('span');
        noteEl.textContent = note;
        row.append(codeEl, noteEl);
        lines.append(row);
      });
      const uses = document.createElement('div');
      uses.className = 'explain-uses';
      const title = document.createElement('strong');
      title.textContent = 'Kegunaannya';
      const list = document.createElement('ul');
      data.uses.forEach((use) => {
        const item = document.createElement('li');
        item.textContent = use;
        list.append(item);
      });
      uses.append(title, list);
      explainPanel.append(lines, uses);
    };
    workspace.append(explainPanel);
    const onCodeChange = () => {
      if (editor.disabled) return;
      window.clearTimeout(liveTimer);
      liveTimer = window.setTimeout(() => {
        renderExplain();
        if (isLivePreview()) showPreview(readCode(), workspaceLanguage());
      }, 350);
    };
    if (cmEditor) {
      cmEditor.on('change', onCodeChange);
    } else {
      editor.addEventListener('input', onCodeChange);
    }
    renderExplain();
    if (isLivePreview()) {
      const resetButton = document.createElement('button');
      resetButton.type = 'button';
      resetButton.className = 'practice-reset';
      resetButton.textContent = 'Kembali ke contoh';
      resetButton.addEventListener('click', () => {
        if (cmEditor) cmEditor.setValue(initialCode);
        else editor.value = initialCode;
        showPreview(initialCode, workspaceLanguage());
      });
      status.insertAdjacentElement('beforebegin', resetButton);
      if (readCode().trim()) showPreview(readCode(), workspaceLanguage());
    }

    window.addEventListener('message', (event) => {
      if (activeFrame && event.source === activeFrame.contentWindow && event.data?.type === 'codemif-practice-output') {
        output.textContent += `${String(event.data.text)}\n`;
      }
    });

    runButton.addEventListener('click', () => {
      const source = editor.value;
      if (!source.trim()) {
        status.textContent = 'Ketik kode terlebih dahulu sebelum menjalankan.';
        editor.focus();
        return;
      }
      const language = (workspace.dataset.language || '').toLowerCase();
      runButton.disabled = true;
      runButton.textContent = 'Menjalankan...';
      setOutput('');
      if (language === 'python' || language === 'py') {
        activeFrame?.remove();
        activeFrame = null;
        output.hidden = false;
        status.textContent = 'Menyiapkan Python di browser; pemakaian pertama mengunduh runtime beberapa MB.';
        const script = document.querySelector('script[src*="assets/js/app.js"]');
        const workerUrl = new URL('./python-practice-worker.js', script?.src || window.location.href);
        activeWorker?.terminate();
        try {
          activeWorker = new Worker(workerUrl);
        } catch (error) {
          finishRun(`Runtime Python gagal dimulai: ${error instanceof Error ? error.message : String(error)}`);
          return;
        }
        const worker = activeWorker;
        worker.addEventListener('message', (event) => {
          if (activeWorker !== worker) return;
          if (event.data?.type === 'output') output.textContent += event.data.text;
          if (event.data?.type === 'done') {
            showGeneratedHtml(output.textContent);
            finishRun('Selesai dijalankan di browser. Jika kode menghasilkan HTML, pratinjaunya tampil di bawah.');
          }
          if (event.data?.type === 'error') finishRun(`Python error: ${event.data.message}`);
          if (event.data?.type === 'ready') status.textContent = 'Python siap; kode tetap berjalan di browser.';
        });
        worker.addEventListener('error', (event) => {
          if (activeWorker === worker) finishRun(`Runtime Python gagal dimuat: ${event.message}`);
        });
        runTimeout = window.setTimeout(() => finishRun('Waktu eksekusi habis. Periksa apakah ada perulangan yang tidak berhenti.'), 60000);
        const inputValues = workspace.querySelector('[data-practice-input]')?.value.split(/\r?\n/) || [];
        activeWorker.postMessage({ code: source, inputs: inputValues });
        return;
      }
      if (['html', 'css', 'javascript', 'js'].includes(language)) {
        status.textContent = `Menjalankan ${language.toUpperCase()} dalam pratinjau browser terisolasi.`;
        showPreview(source, language === 'js' ? 'javascript' : language);
        if (language === 'javascript' || language === 'js') output.hidden = false;
        runButton.disabled = false;
        runButton.textContent = 'Jalankan kode';
        return;
      }
      finishRun(`Runner browser belum mendukung ${language.toUpperCase()}. Kode tetap bisa diketik dan dikirim kepada admin.`);
    });

    workspace.closest('form')?.addEventListener('submit', (event) => {
      if (!editor.value.trim()) {
        event.preventDefault();
        status.textContent = 'Ketik hasil praktik sebelum mengirim kepada admin.';
        editor.focus();
      }
    });
  });

  document.querySelectorAll('[data-tutor-suggestion]').forEach((button) => {
    button.addEventListener('click', () => {
      const input = document.getElementById('tutorQuestion');
      if (!input) return;
      input.value = button.dataset.tutorSuggestion || '';
      input.focus();
    });
  });

  if (window.location.hash === '#tutor-chat') {
    const tutorChat = document.getElementById('tutor-chat');
    const tutorMessages = tutorChat?.querySelector('.tutor-messages');
    if (tutorChat && tutorMessages) {
      requestAnimationFrame(() => {
        tutorMessages.scrollTop = tutorMessages.scrollHeight;
        tutorChat.scrollIntoView({ block: 'end' });
      });
    }
  }

  const tutorForm = document.querySelector('.tutor-prompt');
  if (tutorForm) {
    let tutorSending = false;
    tutorForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (tutorSending) return;

      const input = tutorForm.querySelector('#tutorQuestion');
      const messages = document.querySelector('.tutor-messages');
      const button = tutorForm.querySelector('button[type="submit"]');
      const question = input?.value.trim() || '';
      if (!input || !messages || !button || !question) return;

      tutorSending = true;
      const originalButtonHtml = button.innerHTML;
      button.disabled = true;
      messages.querySelector('.tutor-suggestions')?.remove();

      const userMessage = document.createElement('article');
      userMessage.className = 'tutor-message user';
      const userName = document.createElement('strong');
      userName.textContent = 'Kamu';
      const userText = document.createElement('p');
      userText.textContent = question;
      userMessage.append(userName, userText);
      messages.append(userMessage);

      const assistantMessage = document.createElement('article');
      assistantMessage.className = 'tutor-message assistant';
      assistantMessage.classList.add('is-generating');
      const assistantName = document.createElement('strong');
      assistantName.textContent = 'Tutor AI';
      const assistantText = document.createElement('p');
      assistantMessage.append(assistantName, assistantText);
      messages.append(assistantMessage);
      messages.scrollTop = messages.scrollHeight;

      let hasContent = false;
      let completed = false;
      let streamFinished = false;
      let animationFrame = 0;
      let lastFrameTime = 0;
      let elapsedTypingTime = 0;
      let streamedText = '';
      const pendingCharacters = [];
      let resolveTyping;
      const typingFinished = new Promise((resolve) => { resolveTyping = resolve; });
      const finishTypingIfReady = () => {
        if (streamFinished && pendingCharacters.length === 0) {
          assistantMessage.classList.remove('is-generating');
          resolveTyping();
          return true;
        }
        return false;
      };
      const animateTyping = (timestamp) => {
        animationFrame = 0;
        if (!lastFrameTime) lastFrameTime = timestamp;
        elapsedTypingTime += timestamp - lastFrameTime;
        lastFrameTime = timestamp;

        const charactersToShow = Math.min(pendingCharacters.length, Math.floor(elapsedTypingTime / 8));
        if (charactersToShow > 0) {
          const visibleText = pendingCharacters.splice(0, charactersToShow).join('');
          elapsedTypingTime %= 8;
          streamedText += visibleText;
          renderTutorMarkdown(assistantText, streamedText, true);
          hasContent = true;
          messages.scrollTop = messages.scrollHeight;
        }

        if (pendingCharacters.length > 0) {
          animationFrame = window.requestAnimationFrame(animateTyping);
        } else {
          lastFrameTime = 0;
          finishTypingIfReady();
        }
      };
      const queueTyping = (text) => {
        pendingCharacters.push(...Array.from(text));
        if (!animationFrame) animationFrame = window.requestAnimationFrame(animateTyping);
      };
      const handleLine = (line) => {
        if (!line.trim()) return;
        const eventData = JSON.parse(line);
        if (eventData.type === 'chunk' && typeof eventData.content === 'string') {
          queueTyping(eventData.content);
        } else if (eventData.type === 'error') {
          throw new Error(eventData.message || 'Tutor AI gagal menjawab.');
        } else if (eventData.type === 'done') {
          completed = true;
          streamFinished = true;
          finishTypingIfReady();
        }
      };

      try {
        const response = await fetch(tutorForm.getAttribute('action') || window.location.href, {
          method: 'POST',
          body: new FormData(tutorForm),
          headers: { Accept: 'application/x-ndjson' },
          credentials: 'same-origin',
        });
        const contentType = response.headers.get('content-type') || '';
        if (!contentType.includes('application/x-ndjson')) {
          if (response.redirected) {
            throw new Error('Sesi login berakhir. Silakan masuk kembali, lalu coba lagi.');
          }
          throw new Error(`Server mengirim respons yang tidak sesuai (HTTP ${response.status}). Muat ulang halaman lalu coba lagi.`);
        }
        if (!response.body) throw new Error('Browser tidak mendukung jawaban streaming.');

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        while (true) {
          const { value, done } = await reader.read();
          if (done) break;
          buffer += decoder.decode(value, { stream: true });
          const lines = buffer.split('\n');
          buffer = lines.pop() || '';
          lines.forEach(handleLine);
        }
        buffer += decoder.decode();
        if (buffer.trim()) handleLine(buffer);
        if (!completed) throw new Error('Koneksi terputus sebelum jawaban selesai.');
        await typingFinished;
        renderTutorMarkdown(assistantText, streamedText);
        input.value = '';
      } catch (error) {
        streamFinished = true;
        finishTypingIfReady();
        if (pendingCharacters.length > 0) {
          if (!animationFrame) animationFrame = window.requestAnimationFrame(animateTyping);
          await typingFinished;
        }
        assistantMessage.classList.add('tutor-stream-failed');
        const errorText = error instanceof Error ? error.message : 'Tutor AI gagal menjawab.';
        streamedText = hasContent
          ? `${streamedText}\n\nKoneksi terputus: ${errorText}`
          : errorText;
        renderTutorMarkdown(assistantText, streamedText);
      } finally {
        if (animationFrame) window.cancelAnimationFrame(animationFrame);
        tutorSending = false;
        button.disabled = false;
        button.innerHTML = originalButtonHtml;
        input.focus();
        messages.scrollTop = messages.scrollHeight;
      }
    });
  }

  document.querySelectorAll('[data-confirm]').forEach((link) => {
    link.addEventListener('click', (event) => {
      if (!window.confirm(link.dataset.confirm || 'Lanjutkan?')) event.preventDefault();
    });
  });

  document.querySelectorAll('form').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (form.classList.contains('review-form') || form.classList.contains('tutor-prompt') || form.classList.contains('chat-submit-form')) return;
      const button = event.submitter || form.querySelector('button[type="submit"]');
      if (button && !button.disabled) {
        button.dataset.originalText = button.textContent;
        button.disabled = true;
      }
    });
  });
});
