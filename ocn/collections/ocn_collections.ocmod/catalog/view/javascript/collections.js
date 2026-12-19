(() => {
  if (customElements.get('ocn-collections-tabs')) return

  // The script runs in <head>: the element can be upgraded before its children are parsed,
  // so tabs are looked up when an event arrives, not when the element is connected.
  class CollectionsTabs extends HTMLElement {
    connectedCallback() {
      this.abort?.abort()
      this.abort = new AbortController()
      const {signal} = this.abort

      this.addEventListener('click', event => {
        const tab = event.target.closest('[role="tab"]')
        if (tab && this.contains(tab)) this.show(tab)
      }, {signal})

      this.addEventListener('keydown', event => {
        const tabs = this.tabs()
        const index = tabs.indexOf(event.target.closest('[role="tab"]'))
        if (index < 0) return
        const rtl = getComputedStyle(this).direction === 'rtl'
        const next = {
          ArrowRight: index + (rtl ? -1 : 1),
          ArrowLeft: index + (rtl ? 1 : -1),
          Home: 0,
          End: tabs.length - 1
        }[event.key]
        if (next === undefined) return
        event.preventDefault()
        this.show(tabs[(next + tabs.length) % tabs.length], true)
      }, {signal})
    }

    disconnectedCallback() {
      this.abort?.abort()
    }

    tabs() {
      return [...this.querySelectorAll('[role="tab"]')]
    }

    show(tab, focus = false) {
      for (const item of this.tabs()) {
        const selected = item === tab
        item.setAttribute('aria-selected', String(selected))
        item.tabIndex = selected ? 0 : -1
        const panel = document.getElementById(item.getAttribute('aria-controls'))
        if (panel) panel.hidden = !selected
      }
      if (focus) tab.focus()
    }
  }

  customElements.define('ocn-collections-tabs', CollectionsTabs)
})()
