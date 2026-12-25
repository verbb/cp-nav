(function($) {

if (typeof Craft.CpNav === typeof undefined) {
    Craft.CpNav = {};
}

// Wait for CP Nav menu markup (injected after initial page load).
function waitForElm(selector) {
    return new Promise((resolve) => {
        const existing = document.querySelector(selector);

        if (existing) {
            resolve(existing);
            return;
        }

        const observer = new MutationObserver(() => {
            const el = document.querySelector(selector);

            if (el) {
                observer.disconnect();
                resolve(el);
            }
        });

        observer.observe(document.documentElement, { childList: true, subtree: true });
    });
}

/**
 * Optional decoration hooks on Craft's native `#nav`.
 * Divider styles key off server-rendered `id="nav-divider-*"` in CSS (no FOUT).
 * JS only adds convenience markers + inert click handling.
 */
Craft.CpNav.decorateNav = function($nav) {
    $nav.addClass('cp-nav-menu');

    $nav.find('li[id^="nav-divider-"]').each(function() {
        const $li = $(this);
        $li.attr('data-type', 'divider');

        // Craft still renders an <a>; keep it inert for keyboard/click.
        $li.find('a').on('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
        });
    });

    // Craft's root URL matching runs after the nav event. Restore native selection
    // when the current destination now lives beneath a different sidebar item.
    const current = new URL(window.location.href);
    // Craft adds `site` to its own links on multi-site installs, and picks a site for addresses without one.
    const currentSite = current.searchParams.get('site') ?? Craft.sites?.find((site) => site.id === Craft.siteId)?.handle;
    // Sites can rename the query parameter that holds the path.
    const pathParam = Craft.pathParam || 'p';
    const routePath = (url) => (url.searchParams.get(pathParam) || url.pathname).replace(/^\/+|\/+$/g, '');
    const currentPaths = [routePath(current)];
    const accountPath = routePath(new URL(Craft.getCpUrl('myaccount'), current));
    // Craft selects Users for My Account and its subpages, even after Users moves.
    if (currentPaths[0] === accountPath || currentPaths[0].startsWith(accountPath + '/')) {
        currentPaths.push(routePath(new URL(Craft.getCpUrl('users'), current)));
    }
    let selected = null;
    let longestPath = -1;
    $nav.find('a[href]').each(function() {
        // An address the browser can't parse, such as `https://`, has an empty origin.
        if (this.origin !== current.origin || this.target === '_blank' || this.getAttribute('href').startsWith('#')) {
            return;
        }
        const url = new URL(this.href);
        const path = routePath(url);
        if (!path || !currentPaths.some((currentPath) => currentPath === path || currentPath.startsWith(path + '/'))) {
            return;
        }
        if ([...url.searchParams].some(([key, value]) => key !== pathParam && (key === 'site' ? currentSite : current.searchParams.get(key)) !== value)) {
            return;
        }
        if (path.length > longestPath) {
            selected = this;
            longestPath = path.length;
        }
    });
    if (selected?.hasAttribute('data-cpnav-relocated')) {
        $nav.find('.nav-item.sel craft-disclosure').attr('state', 'collapsed');
        $nav.find('.sel').removeClass('sel');
        $nav.find('a[aria-current]').removeAttr('aria-current');
        // Craft draws its markers from the links, not only from their rows.
        const select = ($item, current) => {
            $item.children('.nav-item').addClass('sel').children('a').addClass('sel').attr('aria-current', current);
            $item.find('craft-disclosure').first().attr('state', 'expanded');
        };
        const $row = $(selected).closest('li');
        select($row, 'page');
        select($row.parent('ul').closest('li'), 'true');
    }
};

Craft.CpNav.InitMenuItems = Garnish.Base.extend({
    init: function() {
        waitForElm('#global-sidebar #nav').then((nav) => {
            Craft.CpNav.decorateNav($(nav));
        });
    },
});

// Initialize on-load, but available as a function to re-trigger for previews
new Craft.CpNav.InitMenuItems();

})(jQuery);
