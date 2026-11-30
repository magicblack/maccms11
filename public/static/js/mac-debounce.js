/**
 * MacDebounce：前台「上传 / 提交 / 支付」防连点的公共模块。
 *
 * 放在主题无关的 /static/js/（同 htmx）：default、kanju、PB 三套前台共用这一份，kanju 不违反
 * 「不复用 default 主题脚本」的裁定 14。浏览器里以经典脚本加载，挂到 window.MacDebounce；
 * Node（tests/js）里可直接 require。两种用法：
 *
 * 1) 在途锁——有网络请求的按钮 / 表单用这个：请求返回前同一元素再触发一律忽略。
 *      if (!MacDebounce.lock(btn)) return;      // 已在途 → false
 *      api(...).then(ok, fail);                 // 失败分支里 MacDebounce.unlock(btn)
 *    按 data-mac-busy 判定而不只靠 disabled：<a> 没有 disabled，键盘 / 程序化 click() 也绕得过
 *    pointer-events。成功后整页刷新 / 跳转的，成功分支可以不解锁，避免刷新前的窗口再点一次。
 *    兜底：timeout（默认 30s）后自动解锁，请求挂死也不会留下一颗永远点不动的按钮。
 *
 * 2) 时间窗去抖——没有明确「请求结束」时机的场景：
 *      var onClick = MacDebounce.debounce(fn, 800, { leading: true });   // 首次立即执行，800ms 内的后续调用被吞
 *      var onInput = MacDebounce.debounce(fn, 300);                      // 经典尾触发：停止调用 300ms 后执行一次
 */
(function (root, factory) {
  'use strict';
  var api = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }
  if (root) {
    root.MacDebounce = api;
  }
})(typeof window !== 'undefined' ? window : null, function () {
  'use strict';

  var BUSY_ATTR = 'data-mac-busy';
  var DEFAULT_TIMEOUT = 30000;

  function isLocked(el) {
    return !!el && el.getAttribute(BUSY_ATTR) === '1';
  }

  function unlock(el) {
    if (!el) return;
    if (el.__macDebounceTimer) {
      clearTimeout(el.__macDebounceTimer);
      el.__macDebounceTimer = null;
    }
    el.removeAttribute(BUSY_ATTR);
    if ('disabled' in el) el.disabled = false;
  }

  /**
   * @param {Element} el
   * @param {{timeout?: number}} [opts] timeout ≤ 0 关闭兜底解锁
   * @returns {boolean} 拿到锁为 true；el 为空或已在途为 false
   */
  function lock(el, opts) {
    if (!el || isLocked(el)) return false;
    el.setAttribute(BUSY_ATTR, '1');
    if ('disabled' in el) el.disabled = true;
    var timeout = opts && typeof opts.timeout === 'number' ? opts.timeout : DEFAULT_TIMEOUT;
    if (timeout > 0) {
      el.__macDebounceTimer = setTimeout(function () {
        el.__macDebounceTimer = null;
        unlock(el);
      }, timeout);
    }
    return true;
  }

  /**
   * @param {Function} fn
   * @param {number} wait 毫秒
   * @param {{leading?: boolean}} [opts] leading=true：首次立即执行，静默 wait 毫秒前的后续调用全部丢弃
   * @returns {Function} 带 cancel() 的包装函数
   */
  function debounce(fn, wait, opts) {
    var leading = !!(opts && opts.leading);
    var timer = null;
    var debounced = function () {
      var ctx = this;
      var args = arguments;
      var callNow = leading && timer === null;
      if (timer !== null) clearTimeout(timer);
      timer = setTimeout(function () {
        timer = null;
        if (!leading) fn.apply(ctx, args);
      }, wait);
      if (callNow) return fn.apply(ctx, args);
      return undefined;
    };
    debounced.cancel = function () {
      if (timer !== null) clearTimeout(timer);
      timer = null;
    };
    return debounced;
  }

  return {
    lock: lock,
    unlock: unlock,
    isLocked: isLocked,
    debounce: debounce
  };
});
