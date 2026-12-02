import { useStorage } from '@vueuse/core';

/**
 * Which lists of pull requests the sidebar shows. Like the theme, the choice is remembered on this computer
 * (Settings → Appearance). Both are on until the user turns one off.
 */
const showRecentlyAdded = useStorage('prism.sidebar.recently-added', true);
const showRecentlyViewed = useStorage('prism.sidebar.recently-viewed', true);

export function useSidebarSections() {
    return { showRecentlyAdded, showRecentlyViewed };
}
