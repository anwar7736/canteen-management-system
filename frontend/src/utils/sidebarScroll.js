const SIDEBAR_SCROLL_KEY = 'canteen-sidebar-scroll-position-v2';

export function rememberSidebarScroll(targetPath) {
    if (typeof window === 'undefined') return;

    if (targetPath === window.location.pathname) {
        window.sessionStorage.removeItem(SIDEBAR_SCROLL_KEY);
        return;
    }

    const sidebar = document.querySelector('.user-sidebar, .admin-sidebar');
    if (!sidebar) return;

    window.sessionStorage.setItem(SIDEBAR_SCROLL_KEY, JSON.stringify({
        targetPath,
        left: sidebar.scrollLeft,
        top: sidebar.scrollTop,
    }));
}

export function restoreSidebarScroll() {
    if (typeof window === 'undefined') return;

    const savedPosition = window.sessionStorage.getItem(SIDEBAR_SCROLL_KEY);
    if (!savedPosition) return;
    window.sessionStorage.removeItem(SIDEBAR_SCROLL_KEY);

    let position;
    try {
        position = JSON.parse(savedPosition);
    } catch (error) {
        console.error('Unable to restore sidebar scroll position:', error);
        return;
    }

    if (
        position?.targetPath !== window.location.pathname
        || !Number.isFinite(position.left)
        || !Number.isFinite(position.top)
    ) {
        return;
    }

    window.requestAnimationFrame(() => {
        window.requestAnimationFrame(() => {
            const sidebar = document.querySelector('.user-sidebar, .admin-sidebar');
            if (!sidebar) return;
            sidebar.scrollTo({left: position.left, top: position.top, behavior: 'auto'});
        });
    });
}
