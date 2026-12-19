// Purchase terms: the module is assigned to a layout position of the product page, the block belongs under the buy button.
(() => {
  const place = () => {
    const target = document.getElementById('product')
    if (!target) return
    for (const block of document.querySelectorAll('[data-ocn-benefits-product]')) {
      if (!target.contains(block)) target.append(block)
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', place, {once: true})
  else place()
})()
