(() => {
  'use strict'

  if (window.ocnFeedbackReady) return
  window.ocnFeedbackReady = true

  // The script is loaded in <head>: everything is found when an event arrives or after DOMContentLoaded.
  let disposeAttachments = null

  function alertBox(type, text) {
    const container = document.getElementById('alert')
    if (!container) return
    const box = document.createElement('div')
    box.className = 'alert alert-' + type + ' alert-dismissible'
    box.setAttribute('role', 'alert')
    box.append(document.createTextNode(text + ' '))
    const close = document.createElement('button')
    close.type = 'button'
    close.className = 'btn-close'
    close.setAttribute('data-bs-dismiss', 'alert')
    close.setAttribute('aria-label', 'Close')
    box.append(close)
    container.prepend(box)
  }

  async function post(form, extra = {}) {
    const response = await fetch(form.action, {
      method: 'POST',
      body: new FormData(form),
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
      ...extra
    })
    if (!response.ok) throw new Error('HTTP ' + response.status)
    return response.json()
  }

  function clearErrors(form) {
    for (const field of form.querySelectorAll('.is-invalid')) field.classList.remove('is-invalid')
    for (const error of form.querySelectorAll('.invalid-feedback')) {
      error.classList.remove('d-block')
      if (error.id !== 'error-media') error.textContent = ''
    }
    document.querySelectorAll('#alert .alert').forEach(box => box.remove())
  }

  function showErrors(form, errors) {
    if (typeof errors === 'string') errors = { warning: errors }
    for (const [key, text] of Object.entries(errors)) {
      if (key === 'warning') {
        alertBox('danger', text)
        continue
      }
      const name = key.replaceAll('_', '-')
      form.querySelector('#input-' + name)?.classList.add('is-invalid')
      form.querySelector('[name="' + key + '"]')?.classList.add('is-invalid')
      const error = form.querySelector('#error-' + name)
      if (error) {
        error.textContent = text
        error.classList.add('d-block')
      } else alertBox('danger', text)
    }
  }

  /* Reviews / questions switch */
  function selectFeedback(root, name) {
    for (const button of root.querySelectorAll('[data-feedback-show]')) {
      const selected = button.dataset.feedbackShow === name
      button.setAttribute('aria-pressed', String(selected))
      button.classList.toggle('active', selected)
      document.getElementById(button.getAttribute('aria-controls')).hidden = !selected
    }
  }

  /* Attachments of the review form */
  function initAttachments(box) {
    const input = box.querySelector('#input-media')
    const list = box.querySelector('[data-review-files]')
    const count = box.querySelector('[data-review-count]')
    const error = box.querySelector('#error-media')
    const skip = box.querySelector('[data-review-skip]')
    const labels = box.dataset
    const previews = new Map()
    const events = new AbortController()
    const { signal } = events

    function message(text = '', rejected = false) {
      input.classList.toggle('is-invalid', !!text)
      input.setAttribute('aria-invalid', String(!!text))
      error.textContent = text
      error.classList.toggle('d-block', !!text)
      skip.hidden = !rejected
    }

    function restoreFiles() {
      // The picker replaces its FileList on each selection: submit exactly the local files still shown.
      const transfer = new DataTransfer()
      for (const { file } of previews.values()) transfer.items.add(file)
      input.files = transfer.files
    }

    function bytes() {
      return [...list.children].reduce((total, item) => total + Number(item.dataset.bytes || 0), 0)
    }

    function update() {
      const length = list.childElementCount
      count.textContent = length + ' / 4'
      message(length > 4 ? labels.count : bytes() > Number(labels.total) ? labels.size : '')
    }

    function preview(file) {
      const item = document.createElement('li')
      item.dataset.reviewItem = ''
      item.dataset.bytes = file.size
      const url = URL.createObjectURL(file)
      previews.set(item, { file, url })
      const video = /\.(mp4|webm)$/i.test(file.name)
      const media = document.createElement(video ? 'video' : 'img')
      if (video) {
        media.controls = true
        media.playsInline = true
        media.preload = 'metadata'
        media.setAttribute('aria-label', file.name)
      } else media.alt = file.name
      media.src = url
      const remove = document.createElement('button')
      remove.type = 'button'
      remove.dataset.reviewRemove = ''
      remove.setAttribute('aria-label', labels.remove + ' ' + file.name)
      const icon = document.createElement('i')
      icon.className = 'fa-solid fa-xmark'
      icon.setAttribute('aria-hidden', 'true')
      remove.append(icon)
      item.append(media, remove)
      list.append(item)
    }

    function validate(files) {
      if (list.childElementCount + files.length > 4) return labels.count
      let total = bytes()
      for (const file of files) {
        const video = /\.(mp4|webm)$/i.test(file.name)
        if (!video && !/\.(jpe?g|png|webp)$/i.test(file.name)) return labels.format
        if (!file.size || file.size > Number(video ? labels.video : labels.image)) return labels.size
        total += file.size
      }
      return total > Number(labels.total) ? labels.size : ''
    }

    // Unchecked values survive a language change, but are not posted.
    for (const keep of list.querySelectorAll('input:not(:checked)')) {
      const item = keep.closest('li')
      list.before(keep)
      item.remove()
    }
    for (const file of input.files) preview(file)
    update()
    input.addEventListener('change', () => {
      const files = [...input.files]
      const problem = validate(files)
      if (!problem) for (const file of files) preview(file)
      restoreFiles()
      if (problem) message(problem, true)
      else update()
    }, { signal })
    skip.addEventListener('click', () => {
      update()
      input.focus()
    }, { signal })
    list.addEventListener('click', event => {
      const item = event.target.closest('[data-review-remove]')?.closest('li')
      if (!item) return
      const next = item.nextElementSibling || item.previousElementSibling
      const keep = item.querySelector('input')
      if (keep) {
        keep.checked = false
        list.before(keep)
      } else {
        URL.revokeObjectURL(previews.get(item).url)
        previews.delete(item)
        restoreFiles()
      }
      item.remove()
      update()
      ;(next?.querySelector('button') || input).focus()
    }, { signal })
    disposeAttachments = () => {
      events.abort()
      for (const [item, { url }] of previews) {
        URL.revokeObjectURL(url)
        item.remove()
      }
      disposeAttachments = null
    }
  }

  function init() {
    disposeAttachments?.()
    const attachments = document.querySelector('[data-review-attachments]')
    if (attachments) initAttachments(attachments)
    const root = document.querySelector('[data-ocn-feedback]')
    const questions = document.querySelector('[data-ocn-questions]')
    const counter = root?.querySelector('[data-question-count]')
    if (counter && questions) counter.textContent = '(' + questions.dataset.total + ')'
  }

  /* Review submission: the standard form script cannot send files, so this one replaces it. */
  document.addEventListener('submit', async event => {
    const form = event.target
    if (!(form instanceof HTMLFormElement) || !form.matches('form[data-ocn-review-form]')) return
    event.preventDefault()
    event.stopImmediatePropagation()
    const button = form.querySelector('#button-review')
    if (button.disabled) return
    button.disabled = true
    form.setAttribute('aria-busy', 'true')
    try {
      const json = await post(form)
      clearErrors(form)
      if (json.error) showErrors(form, json.error)
      if (json.success) {
        alertBox('success', json.success)
        disposeAttachments?.()
        const edited = form.elements.namedItem('ocn_edit_id')
        const compose = form.closest('[data-ocn-review-compose]')
        const status = compose?.parentElement.querySelector('[data-review-state]')
        if (status) {
          status.querySelector('span').textContent = edited ? status.dataset.editPending : status.dataset.pending
          status.querySelector('i').className = 'fa-solid fa-clock'
          status.hidden = false
          compose.remove()
          status.focus()
        } else {
          form.querySelector('#input-text').value = ''
          form.querySelectorAll('input[name="rating"]').forEach(radio => { radio.checked = false })
        }
      }
    } catch (error) {
      console.error(error)
      alertBox('danger', form.querySelector('[data-error]')?.dataset.error || String(error.message))
    } finally {
      button.disabled = false
      form.removeAttribute('aria-busy')
    }
  }, true)

  /* Questions */
  document.addEventListener('submit', async event => {
    const form = event.target
    if (!(form instanceof HTMLFormElement) || form.id !== 'form-question') return
    event.preventDefault()
    const submit = form.querySelector('button[type="submit"]')
    const panel = form.closest('[data-ocn-questions]')
    const result = panel.querySelector('[data-question-result]')
    if (submit.disabled) return
    submit.disabled = true
    form.setAttribute('aria-busy', 'true')
    clearErrors(form)
    try {
      const json = await post(form)
      if (!json.success) {
        const text = json.error || form.dataset.failure
        const error = form.querySelector('#error-question')
        form.elements.question.classList.add('is-invalid')
        error.textContent = text
        error.classList.add('d-block')
        form.elements.question.focus()
        return
      }
      form.closest('details').remove()
      panel.querySelector('.ocn-feedback-empty')?.remove()
      result.textContent = json.success
      result.hidden = false
      result.focus()
    } catch {
      alertBox('danger', form.dataset.failure)
    } finally {
      form.removeAttribute('aria-busy')
      submit.disabled = false
    }
  }, true)

  document.addEventListener('click', async event => {
    /* Reviews / questions switch */
    const show = event.target.closest('[data-feedback-show]')
    if (show) {
      selectFeedback(show.closest('[data-ocn-feedback]'), show.dataset.feedbackShow)
      return
    }

    /* Review list pagination replaces the list without reloading the page */
    const page = event.target.closest('#review .pagination a')
    if (page && !event.defaultPrevented && !event.button && !event.ctrlKey && !event.shiftKey && !event.metaKey) {
      event.preventDefault()
      const box = page.closest('#review')
      try {
        const response = await fetch(page.href, { credentials: 'same-origin' })
        if (!response.ok) throw new Error('HTTP ' + response.status)
        box.innerHTML = await response.text()
      } catch (error) {
        console.error(error)
      }
      return
    }

    /* Photo viewer */
    const link = event.target.closest('a[data-review-zoom]')
    if (link && !event.defaultPrevented && !event.button && !event.ctrlKey && !event.shiftKey && !event.metaKey && !event.altKey) {
      event.preventDefault()
      const dialog = document.createElement('dialog')
      dialog.dataset.reviewPhoto = ''
      const image = link.querySelector('img').cloneNode()
      image.loading = 'eager'
      dialog.setAttribute('aria-label', image.alt)
      const close = document.createElement('button')
      close.type = 'button'
      close.setAttribute('aria-label', link.dataset.close)
      close.textContent = '×'
      dialog.append(image, close)
      dialog.addEventListener('click', e => {
        if (e.target !== image) dialog.close()
      })
      dialog.addEventListener('close', () => dialog.remove(), { once: true })
      document.body.append(dialog)
      dialog.showModal()
      return
    }

    /* "Was this review helpful?" */
    const button = event.target.closest('button[data-review-vote]')
    const group = button?.closest('[data-review-helpful]')
    if (!group || group.hasAttribute('aria-busy') || button.getAttribute('aria-pressed') === 'true') return
    const { url, token, reviewHelpful, failure } = group.dataset
    group.setAttribute('aria-busy', 'true')
    try {
      const response = await fetch(url, {
        method: 'POST',
        body: new URLSearchParams({ review_id: reviewHelpful, vote_token: token, vote: button.dataset.reviewVote }),
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin'
      })
      const json = await response.json()
      if (!group.isConnected) return
      if (![0, 1].includes(json?.vote) || !Number.isInteger(json.yes) || !Number.isInteger(json.no)) {
        alertBox('danger', json?.error || failure)
        return
      }
      group.querySelector('[data-vote-count="1"]').textContent = json.yes
      group.querySelector('[data-vote-count="0"]').textContent = json.no
      for (const option of group.querySelectorAll('[data-review-vote]')) {
        option.setAttribute('aria-pressed', String(Number(option.dataset.reviewVote) === json.vote))
      }
    } catch {
      alertBox('danger', failure)
    } finally {
      group.removeAttribute('aria-busy')
    }
  })

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init)
  else init()
})()
