(() => {
  const root = document.querySelector('#os-editor')
  if (!root) return
  const form = root.querySelector('#form-module')
  const list = form.querySelector('#slide-list')
  const reset = root.querySelector('[data-settings-reset]')
  const historyPanel = form.querySelector('[data-settings-history]')
  reset.addEventListener('click', () => {
    if (!form.hasAttribute('aria-busy') && confirm(reset.dataset.confirm)) location.reload()
  })
  const message = form.querySelector('[data-message]')
  const preview = root.querySelector('#os-preview')
  const frame = preview.querySelector('iframe')
  const language = preview.querySelector('select')
  const state = preview.querySelector('[data-state]')
  const loading = state.textContent
  const rows = () => [...list.children]
  const action = (row, name) => row.querySelector('[data-action="' + name + '"]')

  function open(row, show = true) {
    row.querySelector('.os-body').hidden = !show
    action(row,'open').setAttribute('aria-expanded', String(show))
  }

  function redraw() {
    rows().forEach((row, index) => {
      row.querySelector('.os-number').textContent = index + 1
      row.querySelector('[data-order]').value = index
      row.querySelector('[data-caption]').textContent = [...row.querySelectorAll('input[name$="[title]"]')].find(input => input.value.trim())?.value || form.dataset.caption
      action(row,'up').disabled = index === 0
      action(row,'down').disabled = index === list.childElementCount - 1
    })
  }

  function add(source) {
    const prototype = root.querySelector('#os-template')
    const fragment = prototype.content.cloneNode(true)
    const row = fragment.firstElementChild
    const index = Number(list.dataset.next)
    list.dataset.next = index + 1
    for (const node of [row, ...row.querySelectorAll('*')]) {
      for (const attr of node.attributes) {
        if (attr.value.includes('__INDEX__')) attr.value = attr.value.replaceAll('__INDEX__', String(index))
      }
    }
    if (source) {
      for (const field of row.querySelectorAll('input, textarea, select')) {
        const old = source.querySelector('[name="' + field.name.replace('slide[' + index + ']', 'slide[' + source.dataset.slide + ']') + '"]' + (field.type === 'checkbox' ? '[type=checkbox]' : ''))
        if (!old) continue
        if (field.type === 'checkbox') field.checked = old.checked
        else field.value = old.value
      }
      row.querySelectorAll('img').forEach((img,i) => { img.src = source.querySelectorAll('img')[i].src })
      row.querySelectorAll('[data-picker]').forEach(picker => { if (picker.nextElementSibling.value) picker.value = picker.nextElementSibling.value })
      source.after(row)
    } else list.append(row)
    open(row)
    redraw()
    action(row,'open').focus()
    row.scrollIntoView({block:'nearest'})
  }

  const tabs = [...form.querySelectorAll('[data-tab]')]
  function tab(button) {
    for (const item of tabs) {
      item.setAttribute('aria-selected', String(item === button))
      item.tabIndex = item === button ? 0 : -1
      document.getElementById(item.getAttribute('aria-controls')).hidden = item !== button
    }
  }

  tabs.forEach(item => {
    item.addEventListener('keydown', event => {
      const visible = tabs.filter(button => !button.hidden)
      const index = visible.indexOf(event.currentTarget)
      const target = {
        ArrowLeft: (index + visible.length - 1) % visible.length,
        ArrowRight: (index + 1) % visible.length,
        Home: 0,
        End: visible.length - 1
      }[event.key]
      if (target === undefined) return
      event.preventDefault()
      tab(visible[target])
      visible[target].focus()
    })
  })

  function locale(button) {
    const row = button.closest('[data-slide]')
    for (const item of row.querySelectorAll('[data-lang]')) {
      item.classList.toggle('active',item === button)
      item.setAttribute('aria-pressed',String(item === button))
      document.getElementById(item.getAttribute('aria-controls')).hidden = item !== button
    }
  }

  function reveal(field) {
    const id = field.closest('section')?.id
    if (id) tab(form.querySelector('[aria-controls="' + id + '"]'))
    const row = field.closest('[data-slide]')
    if (row) open(row)
    const panel = field.closest('[data-translation]')
    if (panel) locale(row.querySelector('[aria-controls="' + panel.id + '"]'))
    const details = field.closest('details')
    if (details) details.open = true
    field.focus()
  }

  form.addEventListener('click', e => {
    const button = e.target.closest('button')
    if (!button) return
    if (button.dataset.tab) return tab(button)
    if (button.dataset.lang) return locale(button)
    if (button.id === 'button-slide-add') return add()
    const row = button.closest('[data-slide]')
    if (!row) return
    switch (button.dataset.action) {
      case 'open': return open(row, row.querySelector('.os-body').hidden)
      case 'copy': return add(row)
      case 'slide_remove': if (confirm(form.dataset.confirm)) row.remove(); break
      case 'up': row.previousElementSibling?.before(row); break
      case 'down': row.nextElementSibling?.after(row); break
      default: return
    }
    redraw()
  })

  let dragging
  list.addEventListener('dragstart', e => {
    if (!e.target.matches('[draggable]')) return e.preventDefault()
    dragging = e.target.closest('[data-slide]')
    e.dataTransfer.setData('text/plain',dragging.dataset.slide)
    e.dataTransfer.effectAllowed = 'move'
  })
  list.addEventListener('dragover', e => {
    if (!dragging) return
    e.preventDefault()
    const target = e.target.closest('[data-slide]')
    if (target && target !== dragging) {
      const box = target.getBoundingClientRect()
      if (e.clientY > box.top + box.height / 2) target.after(dragging)
      else target.before(dragging)
    }
  })
  list.addEventListener('drop', e => { if (dragging) e.preventDefault() })
  list.addEventListener('dragend', () => { dragging = null; redraw() })

  const height = form.querySelector('[name=height]')
  const mirror = form.querySelector('[data-height]')
  form.addEventListener('input', ({target}) => {
    if (target === height) mirror.value = height.value
    if (target === mirror) height.value = mirror.value
    if (target.matches('[data-picker]')) target.nextElementSibling.value = target.value
    if (target.previousElementSibling?.matches('[data-picker]') && target.validity.valid) target.previousElementSibling.value = target.value || '#ffffff'
    if (target.name?.endsWith('[title]')) redraw()
  })

  form.addEventListener('submit', async e => {
    e.preventDefault()
    if (form.hasAttribute('aria-busy')) return
    const invalid = form.querySelector('input:invalid, textarea:invalid, select:invalid')
    if (invalid) {
      reveal(invalid)
      return invalid.reportValidity()
    }
    message.hidden = true
    form.setAttribute('aria-busy','true')
    try {
      const response = await fetch(form.action, {method:'POST',body:new FormData(form)})
      const data = await response.json()
      if (!response.ok || !data.success) {
        const errors = data.error || {}
        const key = Object.keys(errors)[0]
        const field = [...form.elements].find(item => item.name === key)
        if (field) reveal(field)
        throw new Error((typeof errors === 'string' ? errors : Object.values(errors).join(' ')) || form.dataset.failure)
      }
      if (e.submitter?.hasAttribute('data-close')) return location.assign(root.querySelector('[data-back]').href)
      if (data.module_id) {
        form.elements.module_id.value = data.module_id
        const updated = value => {
          const url = new URL(value,document.baseURI)
          url.searchParams.set('module_id',data.module_id)
          return url.href
        }
        form.action = updated(form.action)
        form.dataset.previewUrl = updated(form.dataset.previewUrl)
        history.replaceState(history.state,'',updated(location.href))
      }
      if (historyPanel) {
        historyPanel.dataset.id = form.elements.module_id.value
        historyPanel.dispatchEvent(new Event('ocn:settings-saved'))
      }
      message.className = 'alert alert-success'
      message.textContent = data.success
    } catch (error) {
      message.className = 'alert alert-danger'
      message.textContent = error instanceof SyntaxError ? form.dataset.failure : error.message
    } finally {
      form.removeAttribute('aria-busy')
      message.hidden = false
      message.scrollIntoView({block:'center'})
    }
  })

  const phone = matchMedia('(max-width: 767px)')
  const tablet = matchMedia('(max-width: 1023px)')
  const defaultDevice = () => preview.querySelector('[data-device="' + (phone.matches ? 'mobile' : tablet.matches ? 'tablet' : 'desktop') + '"]')
  let device = defaultDevice()
  let chosen = false
  const trigger = root.querySelector('[data-preview]')
  const pin = preview.querySelector('[data-preview-pin]')
  const drawer = preview.querySelector('[data-preview-drawer]')
  const desktop = matchMedia('(min-width: 1200px)')
  const key = 'ocn.slider.preview.pinned'
  let pinned = false
  try { pinned = localStorage.getItem(key) === '1' } catch {}
  let timer
  let request
  function resize() {
    if (!frame.parentElement.clientWidth) return
    const width = Number(device.dataset.width)
    const scale = Math.min(1, frame.parentElement.clientWidth / width)
    frame.width = width
    frame.style.left = (frame.parentElement.clientWidth - width * scale) / 2 + "px"
    frame.style.transform = 'scale(' + scale + ')'
    frame.height = Math.ceil(frame.parentElement.clientHeight / scale)
  }

  async function render() {
    clearTimeout(timer)
    if (!preview.open) return
    request?.abort()
    request = new AbortController()
    const body = new FormData(form)
    body.set('preview_device',device.dataset.device)
    body.set('preview_language_id',language.value)
    state.textContent = loading
    frame.hidden = !frame.hasAttribute('srcdoc')
    for (const item of preview.querySelectorAll('[data-device]')) {
      item.classList.toggle('active',item === device)
      item.setAttribute('aria-pressed',String(item === device))
    }
    try {
      const response = await fetch(form.dataset.previewUrl,{method:'POST',body,signal:request.signal})
      if (!response.ok || !response.headers.get('content-type')?.includes('text/html')) throw new Error()
      frame.srcdoc = await response.text()
      frame.hidden = false
      state.textContent = ''
      resize()
    } catch (error) {
      if (error.name !== 'AbortError') {
        state.textContent = form.dataset.failure
        frame.hidden = true
      }
    }
  }
  const toolbar = root.querySelector('.os-actions')
  const tabsBar = form.querySelector('.os-tabs')
  function fitPreview() {
    if (!root.classList.contains('os-pinned')) return
    const bounds = form.getBoundingClientRect()
    preview.style.setProperty('--os-form-height', bounds.height + 'px')
    preview.style.setProperty('--os-form-end', Math.min(innerHeight, bounds.bottom) + 'px')
  }
  function alignPreview() {
    if (!root.classList.contains('os-pinned')) return
    root.style.setProperty('--os-toolbar-height', toolbar.getBoundingClientRect().height + 'px')
    preview.style.setProperty('--os-tabs-height', tabsBar.getBoundingClientRect().height + 'px')
    fitPreview()
  }
  window.addEventListener('scroll', fitPreview, {passive:true})
  window.addEventListener('resize', fitPreview)
  const alignment = new ResizeObserver(alignPreview)
  for (const element of [toolbar, tabsBar, form]) alignment.observe(element, {box:'border-box'})
  function display() {
    const docked = pinned && desktop.matches
    if (preview.open) preview.close()
    root.classList.toggle('os-pinned',docked)
    trigger.setAttribute('aria-expanded','true')
    preview.querySelector('[data-placement]').hidden = !desktop.matches
    pin.setAttribute('aria-pressed',String(docked))
    drawer.setAttribute('aria-pressed',String(!docked))
    pin.classList.toggle('active',docked)
    drawer.classList.toggle('active',!docked)
    if (docked) {
      preview.show()
      alignPreview()
    } else preview.showModal()
    render()
  }
  function schedule() {
    if (!preview.open) return
    clearTimeout(timer)
    timer = setTimeout(render,350)
  }
  root.addEventListener('input', e => { if (!preview.contains(e.target)) schedule() })
  root.addEventListener('change', e => { if (!preview.contains(e.target)) schedule() })
  // OpenCart's file manager sets the image URL without dispatching input.
  new MutationObserver(schedule).observe(list,{childList:true,subtree:true,attributes:true,attributeFilter:['src']})
  trigger.addEventListener('click', () => preview.open ? preview.close() : display())
  function placement(dock) {
    if (dock === pinned || !desktop.matches) return
    pinned = dock
    try { localStorage.setItem(key,pinned ? '1' : '0') } catch {}
    display()
    ;(dock ? pin : drawer).focus({preventScroll:true})
  }
  pin.addEventListener('click', () => placement(true))
  drawer.addEventListener('click', () => placement(false))
  desktop.addEventListener('change', () => { if (preview.open) display() })
  function syncDevice() {
    if (chosen || device === defaultDevice()) return
    device = defaultDevice()
    render()
  }
  phone.addEventListener('change', syncDevice)
  tablet.addEventListener('change', syncDevice)
  preview.addEventListener('keydown', event => {
    if (event.key === 'Escape' && root.classList.contains('os-pinned')) preview.close()
  })
  language.addEventListener('change', render)
  preview.addEventListener('click', e => {
    const button = e.target.closest('[data-device]')
    if (button) { chosen = true; device = button; render() }
    if (e.target.closest('.btn-close')) preview.close()
  })
  preview.addEventListener('close', () => {
    if (preview.open) return
    clearTimeout(timer)
    request?.abort()
    frame.removeAttribute('srcdoc')
    root.classList.remove('os-pinned')
    trigger.setAttribute('aria-expanded','false')
    trigger.focus({preventScroll:true})
  })
  new ResizeObserver(() => { if (preview.open) resize() }).observe(frame.parentElement)
  window.addEventListener('resize', () => { if (preview.open) resize() })
  redraw()
  if (list.firstElementChild) open(list.firstElementChild)
})()
