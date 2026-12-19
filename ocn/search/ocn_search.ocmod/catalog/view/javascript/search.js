/*
 * OCN Search: suggestions under the search fields of the store.
 * Plain JavaScript, no jQuery and no theme helpers. Settings come from the attributes of the script tag
 * (data-url, data-results, data-history, data-labels), added to the head by the package.
 */
(() => {
  const script = document.currentScript || document.querySelector('script[data-ocn-search]')
  if (!script || !script.dataset.url) return

  const config = script.dataset
  let labels = {}
  try { labels = JSON.parse(config.labels || '{}') } catch {}
  const history = config.history === '1'
  const bound = new Map()
  let uid = 0

  function element(tag, text, className) {
    const node = document.createElement(tag)
    if (text) node.textContent = text
    if (className) node.className = className
    return node
  }

  function storageKey() {
    return 'ocn.search.' + new URL(document.baseURI).pathname + '.' + document.documentElement.lang
  }

  function recent() {
    try {
      const list = JSON.parse(localStorage.getItem(storageKey()))
      if (Array.isArray(list)) return list.filter(item => typeof item === 'string').slice(0, 5)
    } catch {}
    return []
  }

  function remember(query) {
    if (!history || query.length < 2 || query.length > 128) return
    try { localStorage.setItem(storageKey(), JSON.stringify([query, ...recent().filter(item => item !== query)].slice(0, 5))) } catch {}
  }

  // Fields of the extended form of the results page (category, subcategories, descriptions) narrow suggestions the same way.
  function filters(input, form) {
    const query = {}
    const scope = form || (input.id === 'input-search' ? document : null)
    if (!scope) return query
    const category = scope.querySelector('[name="category_id"]')
    if (category && category.value && category.value !== '0') query.category_id = category.value
    for (const name of ['sub_category', 'description']) {
      const field = scope.querySelector('input[name="' + name + '"]')
      if (field && field.checked) query[name] = field.value || '1'
    }
    return query
  }

  function attach(input) {
    const form = input.closest('form')
    const anchor = input.closest('.input-group, .form-adorn')
      || (form && form.querySelectorAll('input:not([type=hidden]), select, textarea').length <= 1 ? form : input)
    const container = input.closest('dialog') || document.body
    const box = element('div', '', 'ocn-search-suggest')
    box.id = 'ocn-search-suggest-' + (++uid)
    box.hidden = true
    input.autocomplete = 'off'
    input.setAttribute('aria-controls', box.id)
    input.setAttribute('aria-expanded', 'false')

    const lifetime = new AbortController()
    const { signal } = lifetime
    let timer
    let request

    function place() {
      const rect = anchor.getBoundingClientRect()
      const width = Math.min(Math.max(rect.width, 260), window.innerWidth - 16)
      const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8))
      box.style.left = left + 'px'
      box.style.top = rect.bottom + 4 + 'px'
      box.style.width = width + 'px'
      box.style.maxHeight = Math.max(160, Math.min(window.innerHeight * 0.6, window.innerHeight - rect.bottom - 16)) + 'px'
    }

    function hide() {
      clearTimeout(timer)
      request?.abort()
      box.hidden = true
      box.replaceChildren()
      box.removeAttribute('aria-busy')
      input.setAttribute('aria-expanded', 'false')
    }

    function reveal() {
      if (!box.isConnected) container.append(box)
      place()
      box.hidden = false
      input.setAttribute('aria-expanded', 'true')
    }

    function dispose() {
      hide()
      box.remove()
      lifetime.abort()
      bound.delete(input)
    }

    function params(search) {
      return { search, ...filters(input, form) }
    }

    function fullLink(search) {
      const url = new URL(config.results, document.baseURI)
      for (const [key, value] of Object.entries(params(search))) url.searchParams.set(key, value)
      return url.href
    }

    function link(text, href, query) {
      const a = element('a', text, 'ocn-search-item')
      a.href = href
      a.addEventListener('click', () => remember(query))
      box.append(a)
      return a
    }

    function show() {
      hide()
      const query = input.value.trim()

      if (!query && history) {
        const items = recent()
        if (!items.length) return
        box.append(element('strong', labels.recent, 'ocn-search-title'))
        for (const item of items) link(item, fullLink(item), item)
        const reset = element('button', labels.clear, 'ocn-search-reset')
        reset.type = 'button'
        reset.addEventListener('click', () => {
          try { localStorage.removeItem(storageKey()) } catch {}
          input.focus()
          hide()
        })
        box.append(reset)
        reveal()
      }

      if (query.length < 2 || query.length > 128) return

      request = new AbortController()
      const current = request
      timer = setTimeout(async () => {
        box.setAttribute('aria-busy', 'true')
        try {
          const url = new URL(config.url, document.baseURI)
          for (const [key, value] of Object.entries(params(query))) url.searchParams.set(key, value)
          const response = await fetch(url, { signal: current.signal, cache: 'no-store', headers: { Accept: 'application/json' } })
          if (!response.ok) return
          const data = await response.json()
          if (current.signal.aborted || input.value.trim() !== query || document.activeElement !== input) return
          box.replaceChildren()
          box.removeAttribute('aria-busy')

          if (data.correction) {
            const hint = element('div', '', 'ocn-search-correction')
            hint.setAttribute('role', 'status')
            const icon = element('i', '', 'fa-solid fa-wand-magic-sparkles')
            icon.setAttribute('aria-hidden', 'true')
            const text = element('span', labels.corrected + ' ')
            text.append(element('bdi', data.correction))
            hint.append(icon, text)
            box.append(hint)
          }

          for (const [title, items] of [[labels.products, data.products], [labels.categories, data.categories], [labels.brands, data.manufacturers]]) {
            if (!items?.length) continue
            box.append(element('strong', title, 'ocn-search-title'))
            for (const item of items) {
              const a = link('', item.href, query)
              if (item.thumb) {
                const img = element('img')
                img.alt = ''
                img.loading = 'lazy'
                img.src = item.thumb
                a.append(img)
              }
              const name = element('span', item.name, 'ocn-search-name')
              const code = item.sku ? labels.sku + ' ' + item.sku : item.model
              name.append(element('small', [code, item.stock].filter(Boolean).join(' · ')))
              a.append(name)
              if (item.price) {
                const price = element('b', item.special || item.price, 'ocn-search-price')
                if (item.special) price.append(element('del', item.price))
                a.append(price)
              }
            }
          }

          if (!box.childElementCount) box.append(element('strong', labels.empty, 'ocn-search-title'))
          link(labels.all + ' →', fullLink(query), query).classList.add('ocn-search-all')
          reveal()
        } catch {
          if (!current.signal.aborted) hide()
        }
      }, 220)
    }

    const inside = target => anchor.contains(target) || box.contains(target) || input.contains(target)

    input.addEventListener('input', show, { signal })
    input.addEventListener('focus', event => { if (!box.contains(event.relatedTarget)) show() }, { signal })
    input.addEventListener('click', () => { if (box.hidden) show() }, { signal })
    form?.addEventListener('submit', () => { remember(input.value.trim()); hide() }, { signal })
    document.getElementById('button-search')?.addEventListener('click', () => remember(input.value.trim()), { signal })
    for (const type of ['pointerdown', 'focusin']) {
      document.addEventListener(type, event => { if (!inside(event.target)) hide() }, { signal })
    }
    for (const type of ['resize', 'scroll']) {
      window.addEventListener(type, () => { if (!box.hidden) place() }, { signal, passive: true, capture: true })
    }
    document.addEventListener('keydown', event => {
      if (!inside(event.target) || box.hidden) return
      if (event.key === 'Escape') {
        event.preventDefault()
        input.focus()
        hide()
      } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault()
        const targets = [input, ...box.querySelectorAll('a, button')]
        const next = targets.indexOf(document.activeElement) + (event.key === 'ArrowDown' ? 1 : -1)
        targets[(next + targets.length) % targets.length].focus()
      }
    }, { signal })

    bound.set(input, dispose)
  }

  // Themes that replace parts of the page (AI Simple does) leave detached fields behind and bring new ones.
  function scan() {
    // The suggestions built into AI Simple 4.1.6.0 keep working on stores that still ship them: no second box.
    if (document.querySelector('#ocn-search-offcanvas[data-quick-search]')) return
    for (const [input, dispose] of bound) if (!input.isConnected) dispose()
    for (const input of document.querySelectorAll('input[name="search"]')) {
      if (bound.has(input) || input.disabled || input.closest('[data-ocn-search-off]') || !['text', 'search'].includes(input.type)) continue
      attach(input)
    }
  }

  let queued
  new MutationObserver(() => {
    clearTimeout(queued)
    queued = setTimeout(scan, 100)
  }).observe(document.documentElement, { childList: true, subtree: true })
  scan()
})()
