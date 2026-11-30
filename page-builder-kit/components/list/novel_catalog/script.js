/* 小说书库：移动端高亮项滚入视野 + 顶栏当页展开搜索框 */
(function () {
  var roots = document.querySelectorAll('[data-component="novel_catalog"]');
  if (!roots.length) return;
  roots.forEach(function (root) {
    ['.nv-cat__tabs .is-on', '.nv-cat__subrow .is-on'].forEach(function (sel) {
      var el = root.querySelector(sel);
      if (el && typeof el.scrollIntoView === 'function') {
        try {
          el.scrollIntoView({ inline: 'center', block: 'nearest', behavior: 'instant' });
        } catch (e) {}
      }
    });

    var hero = root.querySelector('.nv-cat__hero');
    var openBtn = root.querySelector('[data-nv-search-open]');
    var closeBtn = root.querySelector('[data-nv-search-close]');
    var form = root.querySelector('[data-nv-search-form]');
    var input = form ? form.querySelector('input[name="wd"]') : null;
    if (!hero || !openBtn || !form || !input) return;

    function openSearch() {
      hero.classList.add('is-searching');
      form.hidden = false;
      openBtn.setAttribute('aria-expanded', 'true');
      requestAnimationFrame(function () {
        input.focus();
      });
    }

    function closeSearch() {
      hero.classList.remove('is-searching');
      form.hidden = true;
      openBtn.setAttribute('aria-expanded', 'false');
    }

    openBtn.addEventListener('click', openSearch);
    if (closeBtn) {
      closeBtn.addEventListener('click', closeSearch);
    }

    input.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        closeSearch();
      }
    });

    form.addEventListener('submit', function (e) {
      var val = (input.value || '').trim();
      if (!val) {
        e.preventDefault();
        input.focus();
        return;
      }
      input.value = val;
    });
  });
})();
