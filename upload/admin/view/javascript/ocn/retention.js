(() => {
  'use strict'

  const list = document.getElementById('extension')
  if (!list || list.dataset.ocnRetention) return
  const text = JSON.parse(document.currentScript.dataset.text)
  const packages = JSON.parse(document.currentScript.dataset.packages)
  list.dataset.ocnRetention = '1'
  let active = false

  // Capture before OpenCart's delegated click handler, also after an AJAX list refresh.
  list.addEventListener('click', event => {
    const link = event.target.closest('a[href]')
    if (!link) return
    const url = new URL(link.href)
    const params = url.searchParams
    const route = params.get('route')
    const instance = route === 'extension/module.delete'
    const match = /^extension\/([a-z0-9_]+)\.uninstall$/.exec(route)
    if (!instance && !match) return
    event.preventDefault()
    event.stopImmediatePropagation()
    if (active || url.origin !== location.origin) return

    const pkg = packages[params.get('extension')]
    const supported = !instance && pkg?.type === match[1] && pkg.code === params.get('code')
    const standard = !supported && !instance
    bootstrap.Tooltip.getInstance(link)?.hide()
    active = true
    openDialog(link, url, instance, supported || standard, standard)
  }, true)

  function openDialog(link, url, instance, supported, standard) {
    const root = document.createElement('div')
    root.id = 'ocn-retention'
    root.className = 'modal'
    root.tabIndex = -1
    root.setAttribute('aria-labelledby', 'ocn-retention-title')
    root.setAttribute('aria-describedby', 'ocn-retention-target')
    root.innerHTML = `
      <div class="modal-dialog modal-dialog-scrollable modal-dialog-centered modal-lg">
        <div class="modal-content">
          <div class="modal-header">
            <h2 class="modal-title fs-5" id="ocn-retention-title"></h2>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
          </div>
          <div class="modal-body">
            <p class="fw-bold text-break" id="ocn-retention-target"></p>
            <div class="alert alert-warning" data-label="text_notice"></div>
            <fieldset>
              <legend class="fs-6 fw-semibold" data-label="text_choice"></legend>
              <div class="form-check mb-2">
                <input type="radio" class="form-check-input" id="ocn-retain" name="ocn_keep" value="1" checked aria-describedby="ocn-retain-help">
                <label class="form-check-label fw-semibold" for="ocn-retain" data-label="text_keep"></label>
                <p class="mb-1" id="ocn-retain-help" data-label="text_keep_help"></p>
              </div>
              <div class="form-check mb-3">
                <input type="radio" class="form-check-input" id="ocn-remove" name="ocn_keep" value="0" aria-describedby="ocn-remove-help">
                <label class="form-check-label fw-semibold" for="ocn-remove" data-label="text_remove"></label>
                <p class="mb-1" id="ocn-remove-help" data-label="text_remove_help"></p>
              </div>
            </fieldset>
            <p class="text-danger-emphasis fw-semibold" id="ocn-retention-impact"></p>
            <p data-label="text_prepare"></p>
            <div class="form-check">
              <input type="checkbox" class="form-check-input" id="ocn-risk-ack" name="ocn_risk_ack" value="1" required autocomplete="off">
              <label class="form-check-label fw-semibold" for="ocn-risk-ack" data-label="text_ack"></label>
            </div>
            <div role="alert" class="alert alert-danger mt-3 mb-0" hidden></div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal" data-label="button_cancel"></button>
            <button type="button" class="btn btn-danger" disabled></button>
          </div>
        </div>
      </div>`
    const find = selector => root.querySelector(selector)
    const action = find('.btn-danger')
    const ack = find('#ocn-risk-ack')
    const error = find('[role="alert"]')
    const label = instance ? text.button_instance : text.button_uninstall
    action.textContent = label
    find('.btn-close').setAttribute('aria-label', text.button_cancel)
    find('h2').textContent = instance ? text.title_instance : text.title_uninstall
    find('#ocn-retention-target').textContent = link.closest('tr')?.cells[0]?.textContent.trim() ||
      url.searchParams.get(instance ? 'module_id' : 'code')
    for (const node of root.querySelectorAll('[data-label]')) node.textContent = text[node.dataset.label]
    if (supported) {
      find('#ocn-retention-impact').textContent = text.text_tables
      if (standard) {
        find('#ocn-retain-help').textContent = url.searchParams.get('route') === 'extension/module.uninstall' ? text.text_standard_help : text.text_settings_help
        find('#ocn-remove-help').textContent = url.searchParams.get('route') === 'extension/module.uninstall' ? text.text_standard_remove : text.text_settings_remove
      }
    } else {
      find('fieldset').remove()
      find('#ocn-retention-impact').textContent = instance ? text.text_instance : text.text_unsupported
    }

    const impact = !instance && text['impact_' + url.searchParams.get('extension')]
    if (impact) {
      const warning = document.createElement('p')
      warning.className = 'alert alert-danger fw-semibold'
      warning.textContent = impact
      find('#ocn-retention-impact').after(warning)
    }

    document.body.append(root)
    const modal = new bootstrap.Modal(root)
    let busy = false
    let completed = false
    root.addEventListener('hide.bs.modal', event => {
      if (busy) event.preventDefault()
    })
    root.addEventListener('hidden.bs.modal', () => {
      active = false
      modal.dispose()
      root.remove()
      if (!completed && link.isConnected) link.focus()
    })
    root.addEventListener('change', event => {
      if (event.target !== ack) ack.checked = false
      action.disabled = busy || !ack.checked
    })
    action.addEventListener('click', async () => {
      if (!ack.checked || busy) return
      const keep = supported && find('#ocn-retain').checked
      busy = true
      error.hidden = true
      action.textContent = text.text_busy
      for (const item of root.querySelectorAll('button, input')) item.disabled = true
      try {
        const response = await fetch(url, {
          method: 'POST',
          headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          body: new URLSearchParams({ ocn_risk_ack: '1', ocn_keep: keep ? '1' : '0' })
        })
        if (!response.ok) throw new Error()
        const json = await response.json()
        if (json.error || !json.success) {
          error.textContent = typeof json.error === 'string' ? json.error : text.error_request
        } else {
          completed = true
          const notice = document.createElement('div')
          notice.className = 'alert alert-success alert-dismissible'
          notice.setAttribute('role', 'status')
          notice.textContent = json.success
          const close = document.createElement('button')
          close.className = 'btn-close'
          close.dataset.bsDismiss = 'alert'
          close.setAttribute('aria-label', text.button_cancel)
          notice.append(close)
          document.getElementById('alert')?.prepend(notice)
        }
      } catch {
        error.textContent = text.error_request
      } finally {
        busy = false
      }
      if (completed) {
        modal.hide()
        const type = document.getElementById('input-type')
        type.focus()
        type.dispatchEvent(new Event('change', { bubbles: true }))
      } else {
        for (const item of root.querySelectorAll('button, input')) item.disabled = false
        action.textContent = label
        ack.checked = false
        action.disabled = true
        error.hidden = false
        ack.focus()
        error.scrollIntoView({ block: 'nearest' })
      }
    })
    modal.show()
  }
})()
