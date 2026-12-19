(() => {
  'use strict'

  // Plain JavaScript: no jQuery, no theme helpers. Works with the standard theme and with AI Simple.
  const url = value => String(value || '').replace(/&amp;/g, '&')

  async function request(address, body) {
    try {
      const response = await fetch(url(address), {
        method: 'POST', body, credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      })
      return await response.json()
    } catch {
      return null
    }
  }

  function init() {
    const form = document.getElementById('ocn-quick-order-form')
    const purchase = document.getElementById('form-product')
    const open = document.getElementById('ocn-quick-order-open')
    if (!form || !purchase || !open || form.dataset.ready) return
    form.dataset.ready = '1'

    const dialog = form.closest('dialog')
    const node = key => dialog.querySelector('[data-qo-' + key + ']')
    const quantity = form.elements.namedItem('quantity')
    const sourceQty = purchase.elements.namedItem('quantity')
    const submit = form.querySelector('[type="submit"]')
    const options = node('options')
    const warning = node('warning')
    const success = node('success')
    const edit = node('edit')
    const unit = node('unit')
    const choices = () => purchase.querySelector('[name^="option["]:not([type=hidden]):not(:disabled)')
    let timer, signature, revision = 0, saving = false

    // Shows or clears the message under a field.
    function feedback(field, message) {
      const target = document.getElementById(field.getAttribute('aria-describedby') || '')
      field.classList.toggle('is-invalid', !!message)
      field.setAttribute('aria-invalid', String(!!message))
      if (target) {
        target.textContent = message || ''
        target.classList.toggle('d-block', !!message)
      }
    }

    // Only the quote and submit routes receive the selected product fields.
    function selection() {
      const body = new FormData()
      body.set('product_id', form.dataset.product)
      body.set('quick_order_token', form.dataset.token)
      body.set('quantity', quantity.value)
      for (const [key, value] of new FormData(purchase)) {
        if (key.startsWith('option[')) body.append(key, value)
      }
      return body
    }

    function errors(error) {
      const notice = typeof error === 'string' ? error : error?.warning || error?.option
      let first
      for (const key of ['quantity', 'name', 'telephone', 'agree']) {
        if (!error?.[key]) continue
        const field = form.elements.namedItem(key)
        feedback(field, error[key])
        first ||= field
      }
      warning.hidden = !notice && !!first
      warning.textContent = notice || form.dataset.failure
      const target = first || warning
      target.focus({ preventScroll: true })
      target.scrollIntoView({ block: 'nearest' })
    }

    function showOptions(items) {
      options.replaceChildren()
      for (const item of items || []) {
        const row = document.createElement('div')
        const key = document.createElement('dt')
        const value = document.createElement('dd')
        key.textContent = item.name + ' · '
        value.textContent = item.value
        row.append(key, value)
        options.append(row)
      }
      options.hidden = !options.childElementCount
    }

    function cancelQuote() {
      revision++
      clearTimeout(timer)
      signature = ''
      submit.disabled = true
    }

    function quote(delay = 0) {
      cancelQuote()
      const current = revision
      warning.hidden = true
      unit.hidden = true
      node('total').textContent = '—'
      for (const button of form.querySelectorAll('[data-qo-step]')) {
        button.disabled = button.dataset.qoStep === '-1'
          ? quantity.valueAsNumber <= Number(quantity.min)
          : !!quantity.max && quantity.valueAsNumber >= Number(quantity.max)
      }
      if (!quantity.validity.valid) {
        feedback(quantity, quantity.dataset.ocnRequiredMessage)
        return
      }
      feedback(quantity, '')
      node('total').textContent = form.dataset.loading
      timer = setTimeout(async () => {
        const json = await request(form.dataset.quote, selection())
        if (current !== revision || !dialog.open || !dialog.isConnected) return
        if (!json?.signature || !json.total || json.error) {
          node('total').textContent = '—'
          errors(json?.error || (json ? null : form.dataset.failure))
          return
        }
        node('product').textContent = json.name
        showOptions(json.options)
        node('total').textContent = json.total
        unit.hidden = Number(json.quantity) <= 1 || !json.price
        unit.querySelector('span').textContent = json.price
        signature = json.signature
        submit.disabled = false
      }, delay)
    }

    // The product form is checked by the browser first: required fields of the product page stop the dialog.
    open.addEventListener('click', event => {
      event.preventDefault()
      if (dialog.open || saving) return
      if (!purchase.checkValidity()) {
        purchase.reportValidity()
        return
      }
      dialog.showModal()
      dialog.scrollTop = 0
      if (!success.hidden) return success.focus()
      quantity.value = sourceQty ? sourceQty.value : quantity.min
      edit.hidden = !choices()
      node('product').textContent = document.querySelector('#product-info h1')?.textContent.trim() || ''
      showOptions([])
      quote()
    })

    edit.addEventListener('click', () => {
      if (sourceQty && quantity.validity.valid) {
        sourceQty.value = quantity.value
        sourceQty.dispatchEvent(new Event('input', { bubbles: true }))
      }
      dialog.close()
      const target = choices()
      target?.focus({ preventScroll: true })
      target?.scrollIntoView({ block: 'center' })
    })
    for (const button of dialog.querySelectorAll('[data-qo-close]')) {
      button.addEventListener('click', () => { if (!saving) dialog.close() })
    }
    dialog.addEventListener('cancel', event => { if (saving) event.preventDefault() })
    dialog.addEventListener('close', cancelQuote)
    // A click on the backdrop closes the dialog.
    dialog.addEventListener('mousedown', event => {
      const box = dialog.getBoundingClientRect()
      const outside = event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom
      if (event.target === dialog && outside && !saving) dialog.close()
    })
    for (const button of form.querySelectorAll('[data-qo-step]')) {
      button.addEventListener('click', () => {
        quantity.stepUp(Number(button.dataset.qoStep))
        quantity.dispatchEvent(new Event('input', { bubbles: true }))
      })
    }
    quantity.addEventListener('input', () => quote(200))

    function validateContact(field) {
      const value = field.value.trim()
      const valid = field.name === 'telephone'
        ? /^\+?[\d ()-]+$/.test(value) && /^\d{7,15}$/.test(value.replace(/\D/g, ''))
        : /\p{L}/u.test(value) && !/[<>]/.test(value)
      field.setCustomValidity(valid ? '' : field.dataset.ocnRequiredMessage)
    }
    const contacts = [form.elements.namedItem('name'), form.elements.namedItem('telephone')]
    const agree = form.elements.namedItem('agree')
    for (const input of contacts) {
      input.addEventListener('input', () => {
        validateContact(input)
        if (input.validity.valid) feedback(input, '')
      })
    }
    agree.addEventListener('change', () => { if (agree.checked) feedback(agree, '') })

    form.addEventListener('submit', async event => {
      event.preventDefault()
      if (saving || !success.hidden) return
      contacts.forEach(validateContact)
      for (const field of [...contacts, agree]) {
        feedback(field, field.validity.valid ? '' : field.dataset.ocnRequiredMessage)
      }
      const invalid = [...contacts, agree].find(field => !field.validity.valid)
      if (invalid) {
        invalid.focus({ preventScroll: true })
        return
      }
      if (!signature || submit.disabled || !dialog.open) return
      const body = selection()
      for (const input of contacts) body.set(input.name, input.value.trim())
      body.set('agree', agree.checked ? '1' : '0')
      body.set('signature', signature)
      saving = true
      warning.hidden = true
      form.inert = true
      form.setAttribute('aria-busy', 'true')
      node('close').disabled = true
      let json
      try {
        json = await request(form.action, body)
      } finally {
        saving = false
        form.inert = false
        form.removeAttribute('aria-busy')
        node('close').disabled = false
      }
      if (!dialog.isConnected) return
      if (json?.success && json.order_id) {
        cancelQuote()
        form.reset()
        form.hidden = true
        node('order').textContent = json.order_id
        success.querySelector('p').textContent = json.success
        success.hidden = false
        success.focus()
        dialog.scrollTop = 0
      } else {
        errors(json?.error || (json ? null : form.dataset.failure))
      }
    })
    open.disabled = false
  }

  // A theme may replace the page content without a reload: bind each new form once.
  function watch() {
    init()
    new MutationObserver(() => init()).observe(document.body, { childList: true, subtree: true })
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', watch)
  else watch()
})()
