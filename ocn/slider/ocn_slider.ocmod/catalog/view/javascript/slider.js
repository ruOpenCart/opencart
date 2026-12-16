(() => {
  if (window.OcnSlider) return

  const mounted = new Map()
  function dispose(root) {
    mounted.get(root)?.()
    mounted.delete(root)
  }

  function boot() {
    for (const root of mounted.keys()) if (!root.isConnected) dispose(root)
    document.querySelectorAll('[data-ocn-slider]').forEach(mount)
  }

  function mount(root) {
    const viewport = root.querySelector('[data-ocn-viewport]')
    const track = root.querySelector('[data-ocn-track]')
    const all = [...root.querySelectorAll('[data-ocn-slide]')]
    if (!viewport || !track || !all.length || mounted.has(root)) return
    const dots = [...root.querySelectorAll('[data-ocn-dot]')]
    const sources = root.querySelectorAll('picture source')
    const prev = root.querySelector('[data-ocn-prev]')
    const next = root.querySelector('[data-ocn-next]')
    const play = root.querySelector('[data-ocn-play]')
    const progress = root.querySelector('[data-ocn-progress]')
    const motion = matchMedia('(prefers-reduced-motion: reduce)')
    const { effect, animation } = root.dataset
    const duration = Number(root.dataset.duration ?? 450)
    const interval = Math.max(1000, Number(root.dataset.interval) || 5000)
    const loop = root.dataset.loop !== '0'
    const controller = new AbortController()
    const on = (node, type, callback, capture = false) => node?.addEventListener(type, callback, { signal: controller.signal, capture })
    let slides = [], index = 0, last = 0, columns = 1, timer, drag, suppress = false
    let hover = false, visible = true, paused = motion.matches
    let previousWidth = -1
    const animations = new Set()

    function animate(element, frames, ms = duration, delay = 0) {
      if (!element || !duration || motion.matches) return
      const item = element.animate(frames, { duration: ms, delay, easing: 'cubic-bezier(.2,.7,.2,1)', fill: 'backwards' })
      animations.add(item)
      item.onfinish = item.oncancel = () => animations.delete(item)
    }

    function clearAnimations() {
      for (const item of animations) item.cancel()
      animations.clear()
    }

    function transition(slide, direction) {
      const image = slide.querySelector('img')
      const enter = {
        vertical: { transform: 'translateY(' + direction * 100 + '%)' },
        fade: { opacity: 0 },
        zoom_in: { opacity: 0, transform: 'scale(.85)' },
        zoom_out: { opacity: 0, transform: 'scale(1.18)' },
        stack: { transform: 'translateX(' + direction * 60 + '%) rotate(' + direction * 5 + 'deg)', opacity: 0 },
        parallax: { transform: 'translateX(' + direction * 100 + '%)' },
        ken_burns: { opacity: 0 }
      }
      if (enter[effect]) animate(slide, [enter[effect], { opacity: 1, transform: 'none' }])
      if (effect === 'parallax') animate(image, [{ transform: 'translateX(' + direction * -36 + '%) scale(1.12)' }, { transform: 'none' }])
      if (effect === 'ken_burns') animate(image, [{ transform: 'scale(1.16) translate(-2%,1%)' }, { transform: 'scale(1)' }], interval)
      if (animation !== 'none') {
        slide.querySelectorAll('.ocn-slider__caption > *').forEach((node, i) =>
          animate(node, [{ opacity: 0, transform: animation === 'up' ? 'translateY(16px)' : 'none' }, { opacity: 1, transform: 'none' }], duration, i * 55))
      }
    }

    function schedule() {
      clearTimeout(timer)
      const running = play && !paused && last && visible && !hover && !drag && !document.hidden
      track.setAttribute('aria-live', running ? 'off' : 'polite')
      if (play) {
        play.setAttribute('aria-label', paused ? play.dataset.play : play.dataset.pauseLabel)
        play.classList.toggle('is-paused', paused)
      }
      if (running) timer = setTimeout(() => go(index + 1), interval)
    }

    function offset(delta = 0) {
      const rtl = getComputedStyle(root).direction === 'rtl'
      const step = (viewport.getBoundingClientRect().width + parseFloat(getComputedStyle(track).columnGap)) / columns
      track.style.transform = 'translate3d(' + ((rtl ? index : -index) * step + delta) + 'px,0,0)'
    }

    function paint(direction = 0) {
      clearAnimations()
      const slideMode = effect === 'slide'
      const focused = root.ownerDocument.activeElement?.closest('[data-ocn-slide]')
      track.style.transitionDuration = direction && !motion.matches ? duration + 'ms' : '0ms'
      if (slideMode) offset()
      slides.forEach((slide, i) => {
        const active = i >= index && i < index + columns
        const wasActive = slide.classList.contains('is-active')
        if (!active && focused === slide) viewport.focus({ preventScroll: true })
        if (direction && !slideMode && wasActive && !active) {
          const exit = effect === 'vertical' ? 'translateY(' + direction * -100 + '%)'
            : effect === 'parallax' ? 'translateX(' + direction * -100 + '%)' : 'none'
          animate(slide, [
            { visibility: 'visible', opacity: 1, transform: 'none' },
            { visibility: 'visible', opacity: exit === 'none' ? 0 : 1, transform: exit }
          ])
        }
        slide.classList.toggle('is-active', active)
        slide.inert = !active
        slide.setAttribute('aria-hidden', String(!active))
        slide.setAttribute('aria-label', (i + 1) + ' / ' + slides.length)
        if (!slideMode) slide.style.gridColumn = active ? String(i - index + 1) : direction ? slide.style.gridColumn : '1'
        if (active && (direction || effect === 'ken_burns') && (!wasActive || !direction || !slideMode)) transition(slide, direction || 1)
      })
      if (prev) prev.disabled = !loop && !index
      if (next) next.disabled = !loop && index === last
      if (progress) {
        progress.max = last + 1
        progress.value = index + 1
      }
      dots.forEach((dot, i) => {
        const pos = slides.indexOf(all[i])
        const active = pos === index
        dot.hidden = pos < 0 || pos > last
        if (!dot.hidden) {
          if (root.dataset.dotLabel) dot.setAttribute('aria-label', root.dataset.dotLabel.replace('%s', pos + 1))
          if (root.dataset.navigation === 'numbers') dot.textContent = String(pos + 1)
        }
        dot.classList.toggle('is-active', active)
        if (active) dot.setAttribute('aria-current', 'true')
        else dot.removeAttribute('aria-current')
        if (active && dot.parentElement.scrollWidth > dot.parentElement.clientWidth) {
          const row = dot.parentElement
          const item = dot.getBoundingClientRect()
          const bounds = row.getBoundingClientRect()
          if (item.left < bounds.left || item.right > bounds.right) row.scrollLeft += item.left - bounds.left + (item.width - bounds.width) / 2
        }
      })
      if (!loop && index === last && last) paused = true
      schedule()
    }

    function go(target) {
      if (!last) return
      const direction = target < index ? -1 : 1
      index = loop ? (target + last + 1) % (last + 1) : Math.max(0, Math.min(last, target))
      paint(direction)
    }

    function resize() {
      const width = root.getBoundingClientRect().width
      if (previousWidth === width) return
      previousWidth = width
      const mode = width < 768 ? 'mobile' : width < 1024 ? 'tablet' : 'desktop'
      // A sidebar can need the mobile artwork even on a wide desktop.
      const media = mode === 'mobile' ? 'all' : 'not all'
      for (const source of sources) if (source.media !== media) source.media = media
      const current = slides[index]
      slides = all.filter(slide => {
        slide.hidden = slide.hasAttribute('data-hide-' + mode)
        if (slide.hidden) {
          slide.classList.remove('is-active')
          slide.inert = true
          slide.setAttribute('aria-hidden', 'true')
        }
        return !slide.hidden
      })
      root.classList.toggle('is-empty', !slides.length)
      const prop = mode === 'mobile' ? '--os-count-m' : mode === 'tablet' ? '--os-count-t' : '--os-count'
      columns = 1
      if (root.dataset.style === 'cards') {
        const requested = Number(getComputedStyle(root).getPropertyValue(prop)) || 1
        const gap = parseFloat(getComputedStyle(track).columnGap) || 0
        // Keep narrow cards usable even when all six columns are enabled.
        const fitting = space => Math.max(1, Math.floor((space + gap) / (136 + gap)))
        columns = Math.min(slides.length || 1, requested, fitting(width))
        if (slides.length > columns && width >= 768 && prev && root.dataset.arrows === 'sides') {
          root.classList.remove('is-static')
          columns = Math.min(columns, fitting(viewport.getBoundingClientRect().width))
        }
      }
      root.style.setProperty('--os-visible', columns)
      last = Math.max(0, slides.length - columns)
      index = Math.min(last, Math.max(0, slides.indexOf(current)))
      root.classList.toggle('is-static', !last)
      viewport.style.touchAction = last ? '' : 'auto'
      viewport.tabIndex = last && root.dataset.keyboard !== '0' ? 0 : -1
      paint()
    }

    on(prev, 'click', () => go(index - 1))
    on(next, 'click', () => go(index + 1))
    dots.forEach((dot, i) => on(dot, 'click', () => go(slides.indexOf(all[i]))))
    on(play, 'click', () => {
      paused = !paused
      if (!paused && !loop && index === last) go(0)
      else schedule()
    })
    on(root, 'focusin', event => {
      if (play && event.target !== play && event.target.matches(':focus-visible')) {
        paused = true
        schedule()
      }
    })
    if (root.dataset.keyboard !== '0') on(root, 'keydown', event => {
      if (!last || event.ctrlKey || event.metaKey || event.altKey) return
      const direction = getComputedStyle(root).direction === 'rtl' ? -1 : 1
      const target = { ArrowRight: index + direction, ArrowLeft: index - direction, Home: 0, End: last }[event.key]
      if (target === undefined) return
      event.preventDefault()
      go(target)
    })
    if (root.dataset.pause !== '0') {
      on(root, 'pointerenter', event => { if (event.pointerType === 'mouse') { hover = true; schedule() } })
      on(root, 'pointerleave', event => { if (event.pointerType === 'mouse') { hover = false; schedule() } })
    }
    on(motion, 'change', () => {
      if (motion.matches) paused = true
      paint()
    })
    on(document, 'visibilitychange', schedule)
    on(viewport, 'pointerdown', event => {
      if (!last || !event.isPrimary || event.button !== 0) return
      drag = { id: event.pointerId, x: event.clientX, y: event.clientY, dx: 0 }
      suppress = false
      schedule()
    })
    on(viewport, 'pointermove', event => {
      if (!drag || event.pointerId !== drag.id) return
      const dx = event.clientX - drag.x
      if (!drag.dx && (Math.abs(dx) < 8 || Math.abs(event.clientY - drag.y) > Math.abs(dx))) return
      if (!drag.dx) viewport.setPointerCapture(drag.id)
      drag.dx = dx
      suppress = true
      if (effect === 'slide' && !motion.matches) {
        track.style.transitionDuration = '0ms'
        offset(dx)
      }
    })
    function endDrag(event) {
      if (!drag || event.pointerId !== drag.id) return
      const dx = drag.dx
      drag = null
      if (event.type === 'pointerup' && Math.abs(dx) >= Math.max(35, viewport.clientWidth / columns * .12)) {
        go(index + (dx < 0 ? 1 : -1) * (getComputedStyle(root).direction === 'rtl' ? -1 : 1))
      } else {
        if (effect === 'slide') offset()
        schedule()
      }
    }
    on(window, 'pointerup', endDrag)
    on(window, 'pointercancel', endDrag)
    on(viewport, 'click', event => {
      if (suppress && event.detail) {
        event.preventDefault()
        event.stopPropagation()
        suppress = false
      }
    }, true)

    const observer = new ResizeObserver(resize)
    observer.observe(root)
    const visibility = new IntersectionObserver(entries => {
      visible = entries[0].isIntersecting
      schedule()
    })
    visibility.observe(root)
    mounted.set(root, () => {
      controller.abort()
      clearTimeout(timer)
      clearAnimations()
      visibility.disconnect()
      observer.disconnect()
      delete root.dataset.ocnReady
    })
    root.dataset.ocnReady = '1'
    resize()
  }

  window.OcnSlider = { boot, dispose }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true })
  else boot()
})()
