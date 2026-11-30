/** kanju 主题 · 会员开通多时长方案 */
(function () {
    'use strict';

    var DURATIONS = [
        { key: 'day', titleKey: 'pay_plan_day', fallback: 'Daily', icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M19.1 4.9l-1.4 1.4M6.3 17.7l-1.4 1.4"/></svg>' },
        { key: 'week', titleKey: 'pay_plan_week', fallback: 'Weekly', icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18"/><circle cx="8" cy="14" r="1"/><circle cx="12" cy="14" r="1"/><circle cx="16" cy="14" r="1"/></svg>' },
        { key: 'month', titleKey: 'pay_plan_month', fallback: 'Monthly', icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M8 3v4M16 3v4M3 10h18M7 14h4M7 17h10"/></svg>' },
        { key: 'year', titleKey: 'pay_plan_year', fallback: 'Yearly', icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><path d="m12 3 2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3 6.4 20.2l1.1-6.2L3 9.6l6.2-.9L12 3Z"/></svg>' }
    ];

    function points(group, duration) {
        if (!group) return 0;
        if (group.prices && group.prices[duration]) return parseInt(group.prices[duration].points, 10) || 0;
        return parseInt(group['points_' + duration] || group['group_points_' + duration], 10) || 0;
    }

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function build(rows, t) {
        var plans = [];
        (rows || []).forEach(function (group) {
            var id = parseInt(group.group_id || group.id, 10);
            var name = group.group_name || group.name || 'Membership';
            DURATIONS.forEach(function (item) {
                var price = points(group, item.key);
                if (!(price > 0)) return;
                plans.push({
                    id: id,
                    name: name,
                    duration: item.key,
                    price: price,
                    title: t ? t(item.titleKey, item.fallback) : item.fallback,
                    icon: item.icon
                });
            });
        });
        if (!plans.length) return '';
        var hint = t ? t('set_membership', 'Membership') : 'Membership';
        return '<div class="k-pay__plans-head"><span class="k-pay__plans-badge">VIP</span><span class="k-pay__plans-hint">' + esc(hint) + '</span></div>' +
            '<div class="k-pay__plans-grid">' + plans.map(function (plan, index) {
                var pointsLabel = t ? t('pay_plan_points', 'Requires {n} points').replace('{n}', String(plan.price)) : 'Requires ' + plan.price + ' points';
                return '<button type="button" class="k-pay__plan' + (index === 0 ? ' is-active' : '') + '" data-k-pay-group="' + plan.id + '" data-k-pay-duration="' + plan.duration + '" data-k-pay-points="' + plan.price + '" data-k-pay-name="' + esc(plan.name) + '" role="radio" aria-checked="' + (index === 0 ? 'true' : 'false') + '">' +
                    '<span class="k-pay__plan-icon">' + plan.icon + '</span>' +
                    '<strong class="k-pay__plan-title">' + esc(plan.title) + '</strong>' +
                    '<span class="k-pay__plan-points">' + esc(pointsLabel) + '</span>' +
                    '</button>';
            }).join('') + '</div>';
    }

    window.kanjuPayPlans = { build: build, durations: DURATIONS, points: points };
}());
