// Установщик Russian Edition: шаги отправляются без перезагрузки страницы, ошибки
// показываются у полей, обновление идёт по шагам. Без jQuery и Bootstrap JS.
(() => {
	'use strict';

	const text = (element, key, fallback) => element?.dataset[key] || fallback;

	function icon(name) {
		const i = document.createElement('i');
		i.className = 'fa-solid ' + name;
		i.setAttribute('aria-hidden', 'true');

		return i;
	}

	// Сообщение сервера может содержать разметку (ссылки), как и в штатном установщике.
	function showAlert(container, type, html) {
		const alert = document.createElement('div');
		const body = document.createElement('div');
		const close = document.createElement('button');

		alert.className = 'alert theme-' + type;
		alert.setAttribute('role', type === 'danger' ? 'alert' : 'status');
		alert.dataset.ocnAlert = '';
		body.innerHTML = html;
		close.type = 'button';
		close.className = 'btn-close';
		close.dataset.ocnDismiss = '';
		close.setAttribute('aria-label', text(document.body, 'close', 'Close'));

		alert.append(icon(type === 'danger' ? 'fa-circle-exclamation' : 'fa-circle-check'), body, close);
		container.prepend(alert);

		return alert;
	}

	function clearErrors(form) {
		form.querySelectorAll('[data-ocn-alert]').forEach((alert) => alert.remove());
		form.querySelectorAll('.is-invalid').forEach((field) => {
			field.classList.remove('is-invalid');
			field.removeAttribute('aria-invalid');
		});
		form.querySelectorAll('.invalid-feedback').forEach((feedback) => {
			feedback.textContent = '';
			feedback.classList.remove('d-block');
		});
	}

	function busy(button, state) {
		if (!button) {
			return;
		}

		button.disabled = state;
		button.setAttribute('aria-busy', state ? 'true' : 'false');
	}

	async function request(url, options = {}) {
		const response = await fetch(url, {
			credentials: 'same-origin',
			headers: {'X-Requested-With': 'XMLHttpRequest'},
			...options
		});

		if (!response.ok) {
			throw new Error(response.status + ' ' + response.statusText);
		}

		return response.json();
	}

	function failed(form, error) {
		console.error(error);
		showAlert(form, 'danger', text(document.body, 'requestError', 'Request failed'));
	}

	// Шаги 2 и 3: форма с data-ocn-step отправляется на data-action.
	document.querySelectorAll('form[data-ocn-step]').forEach((form) => {
		form.addEventListener('submit', async (event) => {
			event.preventDefault();

			const button = form.querySelector('[type="submit"]');

			busy(button, true);
			clearErrors(form);

			try {
				const json = await request(form.dataset.action, {method: 'POST', body: new FormData(form)});

				if (json.redirect) {
					location = json.redirect;

					return;
				}

				if (typeof json.error === 'string') {
					showAlert(form, 'danger', json.error);
				} else if (json.error) {
					let first = null;

					if (json.error.warning) {
						showAlert(form, 'danger', json.error.warning);
					}

					for (const [key, message] of Object.entries(json.error)) {
						const id = key.replaceAll('_', '-');
						const field = document.getElementById('input-' + id);
						const feedback = document.getElementById('error-' + id);

						if (field) {
							field.classList.add('is-invalid');
							field.setAttribute('aria-invalid', 'true');
							first ??= field;
						}

						if (feedback) {
							feedback.innerHTML = message;
							feedback.classList.add('d-block');
						}
					}

					(first || form.querySelector('[data-ocn-alert]'))?.focus?.();

					if (!first) {
						form.querySelector('[data-ocn-alert]')?.scrollIntoView({block: 'center'});
					}
				}
			} catch (error) {
				failed(form, error);
			} finally {
				busy(button, false);
			}
		});

		// Ошибка снимается, как только поле исправляют.
		form.addEventListener('input', (event) => {
			const field = event.target.closest('.is-invalid');

			if (!field) {
				return;
			}

			field.classList.remove('is-invalid');
			field.removeAttribute('aria-invalid');

			const feedback = document.getElementById('error-' + field.id.replace(/^input-/, ''));

			if (feedback) {
				feedback.textContent = '';
				feedback.classList.remove('d-block');
			}
		});
	});

	// Закрытие уведомлений.
	document.addEventListener('click', (event) => {
		event.target.closest('[data-ocn-dismiss]')?.closest('.alert')?.remove();
	});

	// Шаг 3: SSL-настройки есть только у MySQLi и открываются переключателем.
	const driver = document.getElementById('input-db-driver');
	const advanced = document.getElementById('input-db-advanced');
	const panel = document.getElementById('collapse-advanced');

	if (driver) {
		const sync = () => {
			document.querySelectorAll('.db-advanced').forEach((element) => {
				element.hidden = driver.value !== 'mysqli';
			});
		};

		driver.addEventListener('change', sync);
		sync();
	}

	if (advanced && panel) {
		const toggle = () => {
			panel.hidden = !advanced.checked;
			advanced.setAttribute('aria-expanded', advanced.checked ? 'true' : 'false');
		};

		advanced.addEventListener('change', toggle);
		toggle();
	}

	// Шаг 3: установленный пакет всегда скопирован, а нескопированный нельзя установить.
	document.querySelectorAll('[data-ocn-packages]').forEach((packages) => {
		const rows = [...packages.querySelectorAll('[data-ocn-package]')].map((row) => ({
			copy: row.querySelector('[data-ocn-copy]'),
			install: row.querySelector('[data-ocn-install]')
		}));

		rows.forEach(({copy, install}) => {
			install.addEventListener('change', () => {
				copy.checked ||= install.checked;
			});

			copy.addEventListener('change', () => {
				install.checked &&= copy.checked;
			});
		});

		const groups = packages.querySelectorAll('[data-ocn-group]');
		const updateCounts = () => {
			groups.forEach((group) => {
				group.querySelector('[data-copy-count]').textContent = group.querySelectorAll('[data-ocn-copy]:checked').length;
				group.querySelector('[data-install-count]').textContent = group.querySelectorAll('[data-ocn-install]:checked').length;
				group.querySelector('.ocn-group-counts').hidden = false;
			});
		};

		packages.addEventListener('change', updateCounts);
		window.addEventListener('pageshow', updateCounts);
		updateCounts();

		packages.querySelectorAll('[data-ocn-preset]').forEach((button) => {
			button.addEventListener('click', () => {
				const preset = button.dataset.ocnPreset;

				rows.filter(({copy}) => !copy.disabled).forEach(({copy, install}) => {
					copy.checked = preset !== 'none';
					install.checked = preset === 'all' || (preset === 'default' && install.dataset.default === '1');
				});
				updateCounts();
			});
		});
	});

	// Штатные расширения выбираются независимо от наборов OCN.
	const defaults = document.querySelector('[data-default-extensions]');

	if (defaults) {
		const updateCount = () => {
			defaults.querySelector('[data-install-count]').textContent = defaults.querySelectorAll('input:checked').length;
			defaults.querySelector('.ocn-group-counts').hidden = false;
		};

		defaults.addEventListener('change', updateCount);
		window.addEventListener('pageshow', updateCount);
		updateCount();
	}

	// Обновление: шаги upgrade/upgrade_N по очереди, полоса прогресса.
	const upgrade = document.getElementById('button-upgrade');

	if (upgrade) {
		const bar = document.getElementById('progress-bar');
		const output = document.getElementById('progress-text');
		const total = Number(upgrade.dataset.total) || 1;

		const show = (className, html) => {
			output.className = className;
			output.innerHTML = html;
		};

		upgrade.addEventListener('click', async () => {
			let next = 'index.php?route=upgrade/upgrade_1&admin=' + encodeURIComponent(document.getElementById('input-admin').value);
			let step = 1;

			busy(upgrade, true);
			bar.style.width = '0%';
			bar.classList.remove('theme-danger');
			show('', '');

			try {
				while (next) {
					const json = await request(next);

					next = '';

					if (json.redirect) {
						location = json.redirect;

						return;
					}

					if (json.error) {
						bar.classList.add('theme-danger');
						show('fg-danger', json.error);
						break;
					}

					if (json.text) {
						show('fg-success', json.text);
					}

					if (json.success) {
						show('fg-success', json.success);
					}

					bar.style.width = Math.min(100, Math.round((step / total) * 100)) + '%';
					bar.parentElement.setAttribute('aria-valuenow', String(Math.min(100, Math.round((step / total) * 100))));
					step++;

					if (json.next) {
						next = json.next;
					}
				}
			} catch (error) {
				console.error(error);
				bar.classList.add('theme-danger');
				show('fg-danger', text(document.body, 'requestError', 'Request failed'));
			} finally {
				busy(upgrade, false);
			}
		});
	}
})();
