(function () {
    'use strict';

    function hideEmptyTypeGroups(root) {
        if (!root) return;
        var sections = root.querySelectorAll('.mac-vod-type-group');
        for (var i = 0; i < sections.length; i++) {
            var sec = sections[i];
            var grid = sec.querySelector('.mac-vod-type-group__grid');
            if (!grid || !grid.querySelector('.vodlist_item')) {
                sec.style.display = 'none';
            }
        }
    }

    function initLastVodPage() {
        var root = document.querySelector('.last-vod-grouped');
        if (root) {
            hideEmptyTypeGroups(root);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initLastVodPage);
    } else {
        initLastVodPage();
    }
})();
