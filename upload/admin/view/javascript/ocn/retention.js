(() => {
  'use strict'

  const list = document.getElementById('extension')
  if (!list || list.dataset.ocnRetention) return
  const text = JSON.parse(document.currentScript.dataset.text)
  const packages = JSON.parse(document.currentScript.dataset.packages)
  list.dataset.ocnRetention = '1'
  let active = false
  const manager = document.currentScript.dataset.manager
  if (manager) addManager(new URL(manager.replaceAll('&amp;', '&'), document.baseURI))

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

  function addManager(endpoint) {
    const header = list.closest('.card')?.querySelector('.card-header')
    if (!header || endpoint.origin !== location.origin) return
    const node = (tag, classes, value) => {
      const element = document.createElement(tag)
      element.className = classes
      if (value != null) element.textContent = value
      return element
    }
    const button = (label, handler, style = 'outline-primary') => {
      const control = node('button', 'btn text-wrap btn-' + style, label)
      control.type = 'button'
      control.addEventListener('click', handler)
      return control
    }
    const trigger = button(text.button_manager, open)
    trigger.id = 'button-ocn-retention'
    trigger.classList.add('ms-auto', 'btn-sm')
    trigger.setAttribute('aria-haspopup', 'dialog')
    header.classList.add('d-flex', 'align-items-center', 'flex-wrap', 'gap-2')
    header.append(trigger)

    async function request(action, item) {
      const upload = action === 'preview' || action === 'import'
      const body = upload ? new FormData() : new URLSearchParams()
      body.set('action', action)
      if (upload) {
        body.set('file', item.file)
        if (action === 'import') body.set('ticket', item.ticket)
      } else if (action === 'policy') {
        for (const key of ['limit', 'days', 'revision']) body.set(key, item[key])
      } else if (item) {
        if (['compare', 'previewRevert', 'revert', 'rollback', 'discardUndo'].includes(action)) body.set('id', item.id)
        if (['compare', 'previewRevert', 'revert'].includes(action)) body.set('against', item.against)
        if (action === 'previewRevert' || action === 'revert') {
          body.set('ticket', item.ticket)
          body.set('selection', JSON.stringify(item.selection))
        }
        body.set('target', item.target)
        body.set('revision', item.revision)
        if (action === 'restore' && item.selection) body.set('selection', JSON.stringify(item.selection))
      }
      if (['export', 'restore', 'purge', 'import', 'rollback', 'discardUndo', 'policy', 'revert'].includes(action)) body.set('ocn_risk_ack', '1')
      const response = await fetch(endpoint, {
        method: 'POST', body, cache: 'no-store', redirect: 'error',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      })
      if (action === 'export' && response.ok && /^attachment\b/i.test(response.headers.get('Content-Disposition') || '')) {
        const file = await response.blob()
        if (!file.size) throw new Error()
        const link = document.createElement('a')
        link.href = URL.createObjectURL(file)
        link.download = item.target.replace(/[^a-z0-9_-]/gi, '-') + '-snapshot.json'
        document.body.append(link)
        link.click()
        link.remove()
        setTimeout(() => URL.revokeObjectURL(link.href), 60000)
        return { success: text.text_exported }
      }
      const data = await response.json()
      if (typeof data?.error === 'string' && data.error) return { error: data.error }
      if (!response.ok || action === 'export') throw new Error()
      return data
    }

    function open() {
      if (active) return
      active = true
      const root = node('div', 'modal')
      root.id = 'ocn-retention-manager'
      root.tabIndex = -1
      root.setAttribute('aria-labelledby', 'ocn-manager-title')
      root.innerHTML = `
        <div class="modal-dialog modal-dialog-scrollable modal-dialog-centered modal-lg modal-fullscreen-sm-down">
          <div class="modal-content">
            <div class="modal-header">
              <h2 class="modal-title fs-5" id="ocn-manager-title"></h2>
              <button class="btn-close" type="button" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-break" tabindex="-1"></div>
            <div class="modal-footer"></div>
          </div>
        </div>`
      const main = root.querySelector('.modal-body')
      const footer = root.querySelector('.modal-footer')
      const close = root.querySelector('.btn-close')
      close.setAttribute('aria-label', text.button_close)
      root.querySelector('h2').textContent = text.button_manager
      document.body.append(root)
      const modal = new bootstrap.Modal(root)
      let busy = false
      root.addEventListener('hide.bs.modal', event => {
        if (busy) event.preventDefault()
      })
      root.addEventListener('hidden.bs.modal', () => {
        active = false
        modal.dispose()
        root.remove()
        trigger.focus()
      })
      modal.show()
      showList()

      function screen(...actions) {
        main.replaceChildren()
        footer.replaceChildren(...actions)
        main.scrollTop = 0
        main.focus({ preventScroll: true })
      }

      function message(value, style) {
        const notice = node('div', 'alert alert-' + style, value)
        notice.setAttribute('role', style === 'danger' ? 'alert' : 'status')
        main.append(notice)
      }

      async function load(action, item, back = null) {
        const writing = !['view', 'list', 'preview', 'compare', 'previewRevert'].includes(action)
        busy = close.disabled = writing
        screen()
        message(writing ? text.text_pending : text.text_loading, 'info')
        let data
        try {
          data = await request(action, item)
        } catch {
          data = null
        } finally {
          busy = close.disabled = false
        }
        if (!root.isConnected) return
        const diff = action === 'compare' ? data?.comparison : data?.preview
        const valid = action === 'list' ? Array.isArray(data?.items) :
          action === 'preview' ? typeof data?.preview?.target === 'string' &&
            ['settings', 'modules', 'layouts', 'history'].every(key => Array.isArray(data.preview.changes?.[key])) :
          action === 'compare' || action === 'previewRevert' ?
            (action === 'compare' || (typeof diff?.ticket === 'string' && diff.ticket)) &&
            ['settings', 'modules', 'layouts', 'history'].every(key =>
              Array.isArray(diff?.changes?.[key]) && diff.changes[key].every(row =>
                ['add', 'remove', 'update'].includes(row?.change) && Array.isArray(row.fields))) :
          action === 'view' ? ['settings', 'modules', 'layouts', 'history'].every(key => Array.isArray(data?.details?.[key])) :
            typeof data?.success === 'string' && data.success
        if (!valid) {
          screen(button(text.button_refresh, () => showList()))
          if (back) footer.prepend(button(text.button_reselect, back, 'outline-secondary'))
          message(data?.error || text.error_manager_request, 'danger')
          return
        }
        return data
      }

      function summary(item) {
        const box = node('div', 'mb-2')
        const size = new Intl.NumberFormat(document.documentElement.lang || undefined, { style: 'unit', unit: 'byte' }).format(item.bytes)
        const [pkg, type, code] = item.target.split('/')
        const anchor = [...list.querySelectorAll('a[href]')].find(link => {
          const params = new URL(link.href).searchParams
          return params.get('extension') === pkg && params.get('code') === code &&
            ['extension/' + type + '.install', 'extension/' + type + '.uninstall'].includes(params.get('route'))
        })
        const name = anchor?.closest('tr')?.cells[0]?.textContent.trim()
        if (name) box.append(node('h3', 'fs-6 fw-bold mb-1', name))
        box.append(node(name ? 'div' : 'h3', name ? 'small mb-1' : 'fs-6 fw-bold mb-1', item.target),
          node('div', 'small text-body-secondary', item.created + ' · ' + size + ' · ' + (item.installed ? text.text_installed : text.text_removed)))
        return box
      }

      function actions(item) {
        const row = node('div', 'd-flex flex-wrap gap-2')
        row.append(button(text.button_export, () => confirmAction(item, 'export')))
        if (item.available) {
          row.append(button(item.installed ? text.button_restore : text.button_install_restore, () => confirmAction(item, 'restore'), 'primary'))
        }
        row.append(button(text.button_purge, () => confirmAction(item, 'purge'), 'outline-danger'))
        return row
      }

      function undoSummary(item) {
        const counts = node('div', 'd-flex flex-wrap gap-2 small mb-2')
        for (const group of ['settings', 'modules', 'layouts', 'history']) {
          counts.append(node('span', 'border rounded px-2 py-1', text['text_' + group] + ' · ' + item.counts[group]))
        }
        return counts
      }

      function showPolicy(policy) {
        const box = node('details', 'border rounded p-3 mb-3')
        box.append(node('summary', 'fw-semibold', text.text_policy_title + ' · ' + text.text_limit + ' ' + policy.limit + ' · ' + text.text_days + ' ' + policy.days),
          node('p', 'text-body-secondary mt-2 mb-0', text.text_policy_help))
        main.append(box)
        if (!policy.can_modify) return
        const form = node('form', 'row g-2 align-items-end mt-1')
        const field = (key, max) => {
          const label = node('label', 'col-sm', text['text_' + key] + ' (1–' + max + ')')
          const input = node('input', 'form-control mt-1')
          input.type = 'number'
          input.required = true
          input.min = '1'
          input.max = String(max)
          input.value = policy[key]
          label.append(input)
          form.append(label)
          return input
        }
        const limit = field('limit', 50)
        const days = field('days', 365)
        const submit = node('button', 'btn btn-outline-primary', text.button_review_policy)
        submit.type = 'submit'
        const actions = node('div', 'col-sm-auto')
        actions.append(submit)
        form.append(actions)
        box.append(form)
        form.addEventListener('submit', event => {
          event.preventDefault()
          const next = { limit: limit.value, days: days.value, revision: policy.revision }
          screen(button(text.button_cancel, () => showList(), 'outline-secondary'))
          main.append(node('h3', 'fs-5', text.text_policy_title))
          for (const key of ['limit', 'days']) {
            main.append(node('p', 'fw-semibold', text['text_' + key] + ' · ' + policy[key] + ' → ' + next[key]))
          }
          message(text.text_notice, 'warning')
          message(text.text_policy_risk, 'danger')
          acknowledge(text.button_policy, 'danger', async () => {
            const result = await load('policy', next)
            if (result) showList(result.success)
          })
        })
      }

      function pointTitle(point) {
        return point.created + ' · #' + point.id
      }

      async function comparePoints(point, other) {
        const against = other?.id ?? 'current'
        const result = await load('compare', { ...point, against })
        if (!result) return
        const { changes, partial, ticket } = result.comparison
        screen(button(text.button_back, () => showList(null, { ...point, against }), 'outline-secondary'))
        main.append(node('h3', 'fs-5', text.text_diff + ' · ' + point.target),
          node('p', 'fw-semibold', pointTitle(point) + ' → ' + (other ? pointTitle(other) : text.text_current)))
        if (partial) message(text.text_diff_partial, 'warning')
        if (!ticket || !Object.values(changes).some(rows => rows.some(row => row.selectable))) {
          if (Object.values(changes).some(rows => rows.length)) message(text.text_revert_unavailable, 'info')
          return renderDiff(result.comparison)
        }
        message(text.text_revert_help, 'info')
        const selected = { settings: new Set(), modules: new Set(), layouts: new Set(), history: new Set() }
        const count = node('span', 'me-auto fw-semibold')
        count.setAttribute('role', 'status')
        const previewButton = button(text.button_preview_revert, async () => {
          const selection = Object.fromEntries(Object.entries(selected).map(([key, ids]) =>
            [key, Array.from(ids).sort((a, b) => a - b)]))
          const item = { ...point, against, ticket, selection }
          const content = Array.from(main.childNodes)
          const controls = Array.from(footer.childNodes)
          const scroll = main.scrollTop
          const back = () => {
            screen(...controls)
            main.append(...content)
            main.scrollTop = scroll
          }
          const data = await load('previewRevert', item, back)
          if (!data) return
          screen(button(text.button_reselect, back, 'outline-secondary'))
          main.append(node('h3', 'fs-5', text.button_preview_revert + ' · ' + point.target),
            node('p', 'fw-semibold', text.text_current + ' → ' + pointTitle(point)))
          renderDiff(data.preview)
          if (!Object.values(data.preview.changes).some(rows => rows.length)) return
          message(text.text_notice, 'warning')
          message(text.text_auto_undo, 'warning')
          message(text.text_revert_risk, 'danger')
          acknowledge(text.button_revert, 'danger', async () => {
            const done = await load('revert', { ...item, ticket: data.preview.ticket })
            if (!done) return
            document.getElementById('input-type').dispatchEvent(new Event('change', { bubbles: true }))
            showList(done.success)
          })
        }, 'primary')
        footer.prepend(count)
        footer.append(previewButton)
        function update() {
          const total = Object.values(selected).reduce((sum, ids) => sum + ids.size, 0)
          count.textContent = text.text_selected + ' · ' + total
          previewButton.disabled = !total
        }
        update()
        renderDiff(result.comparison, { selected, update })
      }

      function renderDiff({ changes, same }, picker = null) {
        main.append(node('p', 'small text-body-secondary', text.text_diff_mask))
        const styles = { add: 'success', remove: 'danger', update: 'primary' }
        const counts = node('div', 'd-flex flex-wrap gap-2 mb-3')
        const rows = Object.values(changes).flat()
        for (const [action, style] of Object.entries(styles)) {
          counts.append(node('span', 'badge text-bg-' + style,
            text['diff_' + action] + ' · ' + rows.filter(row => row.change === action).length))
        }
        if (same != null) counts.append(node('span', 'badge text-bg-secondary', text.change_same + ' · ' + same))
        main.append(counts)
        if (!rows.length) return message(text.text_diff_empty, 'info')
        for (const [key, entries] of Object.entries(changes)) {
          if (!entries.length) continue
          const section = node('details', 'border rounded mb-2 p-2')
          section.append(node('summary', 'fw-semibold', text['text_' + key] + ' (' + entries.length + ')'))
          section.addEventListener('toggle', () => {
            const wrapper = node('div', 'table-responsive')
            const table = node('table', 'table table-sm mb-0')
            const head = table.createTHead().insertRow()
            for (const label of [text.column_field, text.column_before, text.column_after]) {
              head.append(node('th', 'w-25', label))
            }
            const chosen = picker?.selected[key]
            const checks = new Map()
            const counter = node('span', 'badge text-bg-primary ms-2')
            const checkbox = caption => {
              const box = node('input', 'form-check-input me-2')
              box.type = 'checkbox'
              box.autocomplete = 'off'
              box.setAttribute('aria-label', caption)
              return box
            }
            const all = checkbox(text.text_select_group + ' · ' + text['text_' + key])
            function sync() {
              all.checked = chosen.size === checks.size
              all.indeterminate = !!chosen.size && !all.checked
              counter.textContent = text.text_selected + ' ' + chosen.size + ' / ' + checks.size
              picker.update()
            }
            for (const [index, entry] of entries.entries()) {
              const body = table.createTBody()
              const title = node('th', 'pt-3')
              title.scope = 'rowgroup'
              title.colSpan = 3
              if (chosen) {
                const check = checkbox(text['text_' + key] + ' · ' + entry.label)
                check.disabled = !entry.selectable
                if (entry.selectable) {
                  checks.set(index, check)
                  check.addEventListener('change', () => {
                    if (check.checked) chosen.add(index)
                    else chosen.delete(index)
                    sync()
                  })
                }
                title.append(check)
              }
              title.append(node('span', 'badge me-2 text-bg-' + styles[entry.change], text['diff_' + entry.change]),
                node('span', 'text-break', key === 'settings' ? text.column_store_id + ' ' + entry.label : entry.label))
              body.insertRow().append(title)
              for (const field of entry.fields) {
                const row = body.insertRow()
                row.append(node('th', 'fw-normal', text['column_' + field.name] || field.name))
                for (const value of [field.before, field.after]) {
                  const cell = row.insertCell()
                  cell.style.whiteSpace = 'pre-wrap'
                  cell.textContent = value == null ? '—' : value === '' ? text.text_diff_blank : value
                }
              }
            }
            if (checks.size) {
              const label = node('label', 'my-2')
              label.append(all, text.text_select_group)
              section.append(label)
              section.querySelector('summary').append(counter)
              all.addEventListener('change', () => {
                chosen.clear()
                checks.forEach((box, index) => {
                  box.checked = all.checked
                  if (all.checked) chosen.add(index)
                })
                sync()
              })
              sync()
            }
            wrapper.append(table)
            section.append(wrapper)
          }, { once: true })
          main.append(section)
          section.open = true
        }
      }

      function showUndo(points, previous) {
        main.append(node('h3', 'fs-5 mt-3', text.text_undo_title), node('p', 'text-body-secondary', text.text_undo_help))
        const groups = new Map()
        for (const point of points) {
          if (!groups.has(point.target)) groups.set(point.target, [])
          groups.get(point.target).push(point)
        }
        for (const [target, history] of groups) {
          const card = node('section', 'border rounded p-3 mb-2')
          const select = node('select', 'form-select mb-2')
          select.setAttribute('aria-label', text.text_select_point + ' · ' + target)
          for (const point of history) {
            const option = node('option', '', pointTitle(point))
            option.value = point.id
            select.append(option)
          }
          const against = node('select', 'form-select mb-2')
          against.setAttribute('aria-label', text.text_against + ' · ' + target)
          const current = node('option', '', text.text_current)
          current.value = 'current'
          current.disabled = !history[0].installed
          against.append(current)
          for (const option of select.options) against.append(option.cloneNode(true))
          const fields = node('div', 'row gx-2')
          for (const [control, label] of [[select, text.text_select_point], [against, text.text_against]]) {
            const field = node('label', 'col-sm-6')
            field.append(node('span', 'form-label', label), control)
            fields.append(field)
          }
          if (previous?.target === target && history.some(item => item.id === previous.id)) {
            select.value = previous.id
            if (history.some(item => item.id === previous.against)) against.value = previous.against
          }
          const info = node('div', '')
          const details = node('div', '')
          const update = () => {
            const index = select.selectedIndex
            const point = history[index]
            for (const option of against.options) option.disabled = option.value === point.id
            if (against.value === point.id || (current.disabled && against.value === 'current')) {
              against.value = current.disabled ? (history.find(item => item.id !== point.id)?.id ?? '') : 'current'
            }
            info.replaceChildren(summary(point))
            details.replaceChildren(undoSummary(point))
            const controls = node('div', 'd-flex flex-wrap gap-2')
            if (current.disabled) details.append(node('p', 'text-body-secondary', text.text_diff_offline))
            const compare = button(text.button_diff, () =>
              comparePoints(point, history.find(item => item.id === against.value)), 'primary')
            compare.disabled = !against.value
            controls.append(compare)
            details.append(controls)
            if (point.can_modify) {
              const rollback = button(text.button_rollback, () => confirmAction(point, 'rollback', null, history.slice(0, index + 1)))
              rollback.disabled = !point.installed || !point.available
              controls.append(rollback, button(text.button_discardUndo, () =>
                confirmAction(point, 'discardUndo', null, history.slice(index)), 'outline-danger'))
            } else {
              details.append(node('p', 'text-body-secondary mb-0', text.text_readonly))
            }
          }
          select.addEventListener('change', update)
          card.append(info, fields, details)
          main.append(card)
          update()
        }
      }

      async function showList(success, previous) {
        const data = await load('list')
        if (!data) return
        screen(button(text.button_refresh, () => showList()), button(text.button_close, () => modal.hide(), 'outline-secondary'))
        if (data.can_import) footer.prepend(button(text.button_import_json, chooseFile, 'primary'))
        if (success) message(success, 'success')
        if (data.policy) showPolicy(data.policy)
        const points = data.undo || []
        if (!data.items.length && !points.length) return message(text.text_empty, 'info')
        if (data.items.length) main.append(node('p', 'text-body-secondary', text.text_manager_help))
        for (const item of data.items) {
          const card = node('section', 'border rounded p-3 mb-2')
          card.append(summary(item))
          if (!item.available) card.append(node('p', 'text-warning-emphasis', text.text_unavailable))
          if (!item.can_modify) card.append(node('p', 'text-body-secondary', text.text_readonly))
          const controls = item.can_modify ? actions(item) : node('div', '')
          controls.prepend(button(text.button_view, () => view(item), 'outline-secondary'))
          card.append(controls)
          main.append(card)
        }
        if (points.length) showUndo(points, previous)
      }

      function chooseFile() {
        const input = node('input', 'form-control')
        input.type = 'file'
        input.id = 'ocn-snapshot-file'
        input.accept = '.json,application/json'
        const label = node('label', 'form-label fw-semibold', text.text_file)
        label.htmlFor = input.id
        const error = node('div', 'invalid-feedback', text.error_import_file)
        error.setAttribute('role', 'alert')
        const compare = button(text.button_preview, () => {
          const file = input.files[0]
          if (file && !compare.disabled) preview(file)
        }, 'primary')
        compare.disabled = true
        input.addEventListener('change', () => {
          const file = input.files[0]
          compare.disabled = !file || !/\.json$/i.test(file.name) || !file.size || file.size > 8 * 1024 * 1024
          input.classList.toggle('is-invalid', compare.disabled)
          input.setAttribute('aria-invalid', String(compare.disabled))
        })
        screen(button(text.button_back, () => showList(), 'outline-secondary'), compare)
        message(text.text_trust, 'warning')
        main.append(label, input, error)
      }

      async function preview(file) {
        const data = await load('preview', { file })
        if (!data) return
        const item = data.preview
        const conflict = Object.values(item.changes).some(rows => rows.some(row => row.change === 'conflict'))
        screen(button(text.button_cancel, () => showList(), 'outline-secondary'))
        main.append(summary({ ...item, bytes: file.size }), node('p', 'mb-2', file.name),
          node('p', 'small', text.text_source_version + ' · ' + (item.source_version || text.text_unknown) +
            ' / ' + text.text_version + ' · ' + (item.version || text.text_unknown)))
        if (!item.source_version || !item.version) message(text.text_unknown_version, 'warning')
        main.append(node('p', '', text.text_compare))
        renderDetails(item.changes, true)
        if (conflict || !item.ticket) {
          message(conflict ? text.text_conflict : text.error_import_preview, 'danger')
          footer.append(button(text.button_import_json, chooseFile))
          return
        }
        message(text.text_notice, 'warning')
        message(text.text_import_risk, 'warning')
        if (item.replace) message(text.text_replace_risk, 'danger')
        acknowledge(text.button_import, item.replace ? 'danger' : 'primary', async () => {
          const result = await load('import', { file, ticket: item.ticket })
          if (result) showList(result.success)
        })
      }

      async function view(item) {
        const data = await load('view', item)
        if (!data) return
        const details = data.details
        const groups = Object.keys(details)
        const total = groups.reduce((count, key) => count + details[key].length, 0)
        const selected = Object.fromEntries(groups.map(key => [key, new Set()]))
        const selectable = item.can_modify && item.available && total
        const count = node('span', 'me-auto fw-semibold')
        count.setAttribute('role', 'status')
        const restore = button(text.button_selected, () => {
          if (restore.disabled) return
          const selection = Object.fromEntries(groups.map(key => [key, [...selected[key]].sort((a, b) => a - b)]))
          const preview = Object.fromEntries(groups.map(key => [key, selection[key].map(index => details[key][index])]))
          confirmAction({ ...item, selection }, 'restore', { preview, title: count.textContent, back: display })
        }, 'primary')

        function display() {
          screen(button(text.button_back, () => showList(), 'outline-secondary'))
          main.append(summary(item), node('p', 'text-body-secondary', text.text_snapshot_contents))
          if (!selectable) {
            renderDetails(details)
            if (item.can_modify) main.append(actions(item))
            return
          }
          footer.prepend(count)
          footer.append(restore)
          main.append(node('p', '', text.text_selection_help))
          const controls = actions(item)
          function update() {
            const size = groups.reduce((n, key) => n + selected[key].size, 0)
            count.textContent = text.text_selected + ' ' + size + ' / ' + total
            restore.disabled = !size
            controls.classList.toggle('d-none', !!size)
            controls.classList.toggle('d-flex', !size)
          }
          renderDetails(details, false, { selected, update })
          main.append(controls)
          update()
        }
        display()
      }

      function renderDetails(details, compare = false, picker = null) {
        const columns = {
          settings: ['store_id', 'key'], modules: ['module_id', 'name'],
          layouts: ['layout_id', 'code', 'position', 'sort_order'], history: ['record_id', 'scope', 'category', 'created']
        }
        for (const [group, keys] of Object.entries(columns)) {
          const rows = details[group]
          const section = node('details', 'border rounded mb-2 p-2')
          section.append(node('summary', 'fw-semibold', text['text_' + group] + ' (' + rows.length + ')'))
          const chosen = picker?.selected[group]
          const badge = node('span', 'badge text-bg-primary ms-2')
          if (chosen) {
            badge.hidden = !chosen.size
            badge.textContent = text.text_selected + ' ' + chosen.size
            section.querySelector('summary').append(badge)
          }
          if (compare && rows.length) {
            keys.unshift('change')
            const counts = node('span', 'd-flex flex-wrap gap-2 small mt-1')
            for (const change of ['add', 'update', 'same', 'conflict']) {
              const count = rows.filter(row => row.change === change).length
              if (count) counts.append(node('span', change === 'conflict' ? 'text-danger fw-bold' : '', text['change_' + change] + ' · ' + count))
            }
            section.querySelector('summary').append(counts)
          }
          main.append(section)
          if (!rows.length) {
            section.append(node('p', 'mt-2 mb-0', text.text_no_entries))
            continue
          }
          section.addEventListener('toggle', () => {
            const wrapper = node('div', 'table-responsive mt-2')
            wrapper.tabIndex = 0
            const table = node('table', 'table table-sm table-striped mb-0')
            const heading = table.createTHead().insertRow()
            const checks = []
            const checkbox = label => {
              const box = node('input', 'form-check-input mt-0')
              box.type = 'checkbox'
              box.autocomplete = 'off'
              box.setAttribute('aria-label', label)
              return box
            }
            const all = checkbox(text.text_select_group + ' ' + text['text_' + group])
            function sync() {
              all.checked = chosen.size === rows.length
              all.indeterminate = !!chosen.size && !all.checked
              badge.hidden = !chosen.size
              badge.textContent = text.text_selected + ' ' + chosen.size
              picker.update()
            }
            if (chosen) {
              const cell = node('th', 'align-middle')
              cell.append(all)
              heading.append(cell)
              all.addEventListener('change', () => {
                chosen.clear()
                checks.forEach((box, i) => {
                  box.checked = all.checked
                  if (all.checked) chosen.add(i)
                })
                sync()
              })
              sync()
            }
            for (const key of keys) heading.append(node('th', 'text-nowrap', text['column_' + key]))
            const body = table.createTBody()
            for (const [index, entry] of rows.entries()) {
              const row = body.insertRow()
              if (chosen) {
                const box = checkbox(text['text_' + group] + ' ' + keys.map(key => entry[key]).join(' · '))
                box.checked = chosen.has(index)
                box.addEventListener('change', () => {
                  if (box.checked) chosen.add(index)
                  else chosen.delete(index)
                  sync()
                })
                checks.push(box)
                row.insertCell().append(box)
              }
              for (const key of keys) {
                const value = entry[key] ?? ''
                const cell = row.insertCell()
                cell.textContent = ['category', 'change'].includes(key) ? (text[key + '_' + value] || value) : value
                if (key === 'change' && value === 'conflict') cell.className = 'table-danger fw-semibold'
              }
            }
            wrapper.append(table)
            section.append(wrapper)
          }, { once: true })
        }
      }

      function confirmAction(item, action, partial = null, chain = null) {
        const install = action === 'restore' && !item.installed
        const label = partial ? (install ? text.button_install_selected : text.button_selected) :
          (install ? text.button_install_restore : text['button_' + action])
        screen(button(text.button_cancel, partial ? partial.back : () => showList(), 'outline-secondary'))
        main.append(summary(item))
        if (chain) {
          main.append(node('p', 'fw-semibold', text.text_selected_point + ' · ' + pointTitle(item)),
            node('h3', 'fs-6', text['text_' + action + '_steps'] + ' (' + chain.length + ')'))
          const steps = node('ol', 'ps-4')
          for (const point of chain) {
            const row = node('li', 'mb-2')
            row.append(node('div', point.id === item.id ? 'fw-bold mb-1' : 'mb-1', pointTitle(point)), undoSummary(point))
            steps.append(row)
          }
          main.append(steps)
        }
        if (partial) {
          main.append(node('p', 'fw-semibold', partial.title))
          renderDetails(partial.preview)
          if (install) message(text.text_selection_install, 'warning')
        }
        message(text.text_notice, 'warning')
        if (action === 'restore') message(text.text_auto_undo, 'warning')
        message(partial ? text.text_selection_risk : text['text_' + (install ? 'install' : action) + '_risk'], 'danger')
        acknowledge(label, action === 'export' ? 'primary' : 'danger', async () => {
          const result = await load(action, item)
          if (!result) return
          if (action === 'restore' || action === 'rollback') document.getElementById('input-type').dispatchEvent(new Event('change', { bubbles: true }))
          showList(result.success)
        })
      }

      function acknowledge(label, style, run) {
        const proceed = button(label, () => {
          if (!busy && ack.checked) return run()
        }, style)
        proceed.disabled = true
        footer.append(proceed)
        main.append(node('p', '', text.text_manager_prepare))
        const group = node('div', 'form-check')
        const ack = node('input', 'form-check-input')
        ack.type = 'checkbox'
        ack.id = 'ocn-manager-ack'
        ack.required = true
        ack.autocomplete = 'off'
        const caption = node('label', 'form-check-label fw-semibold', text.text_manager_ack)
        caption.htmlFor = ack.id
        ack.addEventListener('change', () => { proceed.disabled = !ack.checked })
        group.append(ack, caption)
        main.append(group)
      }
    }
  }
})()
