import { onMounted, onUnmounted, ref, type Ref } from 'vue';

/**
 * Detecta la apertura del teclado virtual en móvil/tablet usando `window.visualViewport`
 * con limpieza determinística mediante `AbortController` al desmontar (WCAG 2.4.11, C3).
 */
export function useVirtualKeyboard(thresholdPx = 140): { isKeyboardOpen: Ref<boolean> } {
    const isKeyboardOpen = ref(false);
    let controller: AbortController | null = null;
    let baselineHeight = 0;

    function hasEditableFocus(): boolean {
        if (typeof document === 'undefined') {
            return false;
        }
        const active = document.activeElement;
        if (!active) {
            return false;
        }
        const tag = active.tagName;
        return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (active as HTMLElement).isContentEditable;
    }

    function evaluate(): void {
        if (typeof window === 'undefined') {
            return;
        }

        const vv = window.visualViewport;
        if (!vv) {
            isKeyboardOpen.value = false;
            return;
        }

        const editing = hasEditableFocus();
        if (!editing && vv.height > baselineHeight) {
            baselineHeight = vv.height;
        }

        const viewportDelta = window.innerHeight - vv.height;
        const baselineDelta = baselineHeight > 0 ? baselineHeight - vv.height : 0;

        isKeyboardOpen.value = viewportDelta > thresholdPx || (editing && baselineDelta > thresholdPx);
    }

    onMounted(() => {
        if (typeof window === 'undefined' || !window.visualViewport) {
            return;
        }

        baselineHeight = Math.max(window.innerHeight, window.visualViewport.height);
        controller = new AbortController();
        const { signal } = controller;

        window.visualViewport.addEventListener('resize', evaluate, { signal });
        window.visualViewport.addEventListener('scroll', evaluate, { signal });
        window.addEventListener('focusin', evaluate, { signal });
        window.addEventListener('focusout', evaluate, { signal });
        evaluate();
    });

    onUnmounted(() => {
        controller?.abort();
        controller = null;
    });

    return { isKeyboardOpen };
}
