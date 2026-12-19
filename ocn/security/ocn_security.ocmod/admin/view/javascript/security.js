(() => {
  const root = document.querySelector('#ocn-security-editor')
  if (!root) return
  const form = root.querySelector('#form-security')
  const message = form.querySelector('[data-message]')
  const historyPanel = form.querySelector('[data-settings-history]')
  const tabs = [...form.querySelectorAll('[data-tab]')]

  function select(button) {
    for (const item of tabs) {
      item.setAttribute('aria-selected', String(item === button))
      item.tabIndex = item === button ? 0 : -1
      document.getElementById(item.getAttribute('aria-controls')).hidden = item !== button
    }
  }

  for (const item of tabs) {
    item.addEventListener('click', () => select(item))
    item.addEventListener('keydown', event => {
      const index = tabs.indexOf(item)
      const target = {
        ArrowLeft: (index + tabs.length - 1) % tabs.length,
        ArrowRight: (index + 1) % tabs.length,
        Home: 0,
        End: tabs.length - 1
      }[event.key]
      if (target === undefined) return
      event.preventDefault()
      select(tabs[target])
      tabs[target].focus()
    })
  }

  form.addEventListener('submit', async event => {
    event.preventDefault()
    if (form.hasAttribute('aria-busy')) return
    const invalid = form.querySelector('input:invalid')
    if (invalid) {
      select(tabs[0])
      return invalid.reportValidity()
    }
    message.hidden = true
    form.setAttribute('aria-busy', 'true')
    try {
      const response = await fetch(form.action, { method: 'POST', body: new FormData(form) })
      const data = await response.json()
      if (!response.ok || !data.success) {
        const errors = data.error || {}
        const field = form.elements[Object.keys(errors)[0]]
        if (field) {
          select(tabs[0])
          field.focus()
        }
        throw new Error((typeof errors === 'string' ? errors : Object.values(errors).join(' ')) || form.dataset.failure)
      }
      if (event.submitter?.hasAttribute('data-close')) return location.assign(root.querySelector('[data-back]').href)
      historyPanel?.dispatchEvent(new Event('ocn:settings-saved'))
      message.className = 'alert alert-success'
      message.textContent = data.success
    } catch (error) {
      message.className = 'alert alert-danger'
      message.textContent = error instanceof SyntaxError ? form.dataset.failure : error.message
    } finally {
      form.removeAttribute('aria-busy')
      message.hidden = false
      message.scrollIntoView({ block: 'center' })
    }
  })
})()
