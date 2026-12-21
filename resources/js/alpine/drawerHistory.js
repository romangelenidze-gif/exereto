let drawerEntry;

export function registerDrawerHistory() {
    drawerEntry = history.state?.exeretoDrawer;
    window.addEventListener('popstate', (event) => {
        if (drawerEntry || event.state?.exeretoDrawer) event.drawerNavigation = true;
        drawerEntry = event.state?.exeretoDrawer;
    }, true);
}

export function trackDrawer(name, watch, setOpen) {
    let active = history.state?.exeretoDrawer === name;
    if (active) setOpen(true);

    watch((open) => {
        if (open === active) return;
        active = open;
        if (open) {
            history.pushState({ ...history.state, exeretoDrawer: name }, '');
            drawerEntry = name;
        } else if (history.state?.exeretoDrawer === name) {
            history.back();
        }
    });

    const onPopState = (event) => {
        const next = event.state?.exeretoDrawer === name;
        if (next === active) return;
        active = next;
        setOpen(next);
    };
    window.addEventListener('popstate', onPopState);
    return () => window.removeEventListener('popstate', onPopState);
}
