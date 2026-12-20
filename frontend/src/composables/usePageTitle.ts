import { shallowRef, onBeforeUnmount } from 'vue'

export type PageTitleGetter = () => string | null | undefined

export const activePageTitle = shallowRef<PageTitleGetter | null>(null)

export function useDynamicPageTitle(getter: PageTitleGetter) {
  activePageTitle.value = getter

  onBeforeUnmount(() => {
    if (activePageTitle.value === getter) {
      activePageTitle.value = null
    }
  })
}
