import { useEffect, useLayoutEffect, useRef, type RefObject } from 'react';

/**
 * 浮层（弹窗、抽屉、侧边菜单、快速跳转）的公共行为：
 *
 * - 返回键 / 侧滑返回 = 关闭最上层浮层：打开时压一条同地址的历史记录，按返回弹出它时关闭浮层，
 *   不会离开当前页面。按钮、Esc 关闭后复用历史记录，返回时跳过已关闭的层。
 * - Esc 只关最上层（确认框叠在抽屉上时不会一起关掉）。
 * - 锁住背景滚动：iOS Safari 上 body overflow:hidden 无效，改为把 body 固定住并记下滚动位置。
 * - 手机键盘弹出时，把可视区域的高度和偏移写进 CSS 变量，浮层只占键盘上方的区域。
 */

/** 触屏设备（手机、平板）。用来决定要不要自动聚焦、回车是否发送等。 */
export function isTouchDevice(): boolean {
  return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches;
}

interface Layer {
  depth: number;
  close: () => void;
}

const layers: Layer[] = [];
let lockCount = 0;
let lockedScrollY = 0;

function historyState() {
  const state = window.history.state;
  return state && typeof state === 'object' ? state : {};
}

function topDepth() {
  return layers.reduce((m, l) => Math.max(m, l.depth), 0);
}

function position() {
  return { href: window.location.href, depth: Number(historyState().__overlayDepth) || 0 };
}

let cursor: ReturnType<typeof position> | undefined;

// React Router 的 pushState/replaceState 不触发 popstate。切页时同步当前记录，
// 确保从另一页返回已关闭过弹窗的页面时能正常停留。
export function syncOverlayPosition() {
  cursor = position();
}

function recordLayer() {
  const current = position();
  // 按按钮或 Esc 关闭时不异步后退，避免返回事件覆盖随后的导航或弹窗。
  // 同一页反复打开浮层直接复用已经关闭的记录。
  if (current.depth > topDepth()) {
    cursor = current;
    return current.depth;
  }
  const depth = current.depth + 1;
  window.history.pushState({ ...historyState(), __overlayDepth: depth }, '');
  syncOverlayPosition();
  return depth;
}

function onPopState() {
  const from = cursor;
  const to = cursor = position();
  if (!from || from.href !== to.href) {
    for (const layer of [...layers].reverse()) layer.close();
    return;
  }
  if (to.depth > from.depth) {
    // 前进经过已关闭的记录不重开旧表单。
    window.history.forward();
    return;
  }
  if (to.depth === from.depth) return;
  const closing = layers.filter((layer) => layer.depth > to.depth);
  if (closing.length) {
    for (const layer of closing.reverse()) layer.close();
    return;
  }
  // 用户按了返回，刚跨过的记录对应的是已关闭浮层。跳过空记录，
  // 落到仍显示的最上层之前。没有浮层时回上一个页面。
  window.history.go(topDepth() - 1 - to.depth);
}

// 下拉、日历等弹层开着时，Esc 只关弹层（由组件自己处理），不连带关掉下面的弹窗。
// 组件在冒泡阶段就会把弹层关掉，所以在捕获阶段先记下「按下 Esc 时有没有弹层开着」。
let escForPicker: KeyboardEvent | null = null;
function onKeyDownCapture(e: KeyboardEvent) {
  escForPicker = e.key === 'Escape' && document.querySelector('.pk-pop[data-state="open"]:not([hidden])') ? e : null;
}

function onKeyDown(e: KeyboardEvent) {
  if (e.key !== 'Escape' || !layers.length) return;
  if (escForPicker === e) return;
  const top = layers.reduce((a, b) => (b.depth > a.depth ? b : a));
  top.close();
}

function updateViewportVars() {
  const vv = window.visualViewport;
  if (!vv) return;
  const root = document.documentElement.style;
  root.setProperty('--vv-height', `${vv.height}px`);
  root.setProperty('--vv-top', `${vv.offsetTop}px`);
}

function lockBody() {
  if (lockCount++ > 0) return;
  lockedScrollY = window.scrollY;
  const b = document.body.style;
  b.position = 'fixed';
  b.top = `-${lockedScrollY}px`;
  b.left = '0';
  b.right = '0';
  b.overflow = 'hidden';
  updateViewportVars();
  window.visualViewport?.addEventListener('resize', updateViewportVars);
  window.visualViewport?.addEventListener('scroll', updateViewportVars);
}

function unlockBody() {
  if (--lockCount > 0) return;
  const b = document.body.style;
  b.position = '';
  b.top = '';
  b.left = '';
  b.right = '';
  b.overflow = '';
  window.scrollTo(0, lockedScrollY);
  window.visualViewport?.removeEventListener('resize', updateViewportVars);
  window.visualViewport?.removeEventListener('scroll', updateViewportVars);
  document.documentElement.style.removeProperty('--vv-height');
  document.documentElement.style.removeProperty('--vv-top');
}

if (typeof window !== 'undefined') {
  window.addEventListener('popstate', onPopState);
  window.addEventListener('keydown', onKeyDownCapture, true);
  window.addEventListener('keydown', onKeyDown);
}

/**
 * 注册一个浮层。open 为 true 期间生效。
 * lockScroll：是否锁住背景滚动（侧边菜单在桌面端常驻，不锁）。
 */
export function useOverlay(open: boolean, onClose: () => void, { lockScroll = true }: { lockScroll?: boolean } = {}) {
  const closeRef = useRef(onClose);
  closeRef.current = onClose;

  useEffect(() => {
    if (!open) return;
    const layer: Layer = { depth: recordLayer(), close: () => closeRef.current() };
    layers.push(layer);
    if (lockScroll) lockBody();

    return () => {
      const i = layers.indexOf(layer);
      if (i >= 0) layers.splice(i, 1);
      if (lockScroll) unlockBody();
    };
  }, [open, lockScroll]);
}

/**
 * 弹窗/抽屉面板在触屏设备上的处理：
 * - 不自动聚焦输入框（否则一打开就弹出键盘、挡住半个表单）；
 * - 输入框获得焦点后，等键盘弹出再把它滚到可视区域中间。
 */
export function useTouchPanel(ref: RefObject<HTMLElement | null>, open: boolean) {
  useLayoutEffect(() => {
    if (!open || !isTouchDevice()) return;
    const panel = ref.current;
    if (!panel) return;
    const active = document.activeElement as HTMLElement | null;
    if (active && panel.contains(active) && active.matches('input, textarea, select, [contenteditable]')) active.blur();
    let timer = 0;
    const onFocus = (e: FocusEvent) => {
      const t = e.target as HTMLElement;
      if (!t.matches('input, textarea, select')) return;
      window.clearTimeout(timer);
      timer = window.setTimeout(() => t.scrollIntoView({ block: 'center', behavior: 'smooth' }), 320);
    };
    panel.addEventListener('focusin', onFocus);
    return () => {
      window.clearTimeout(timer);
      panel.removeEventListener('focusin', onFocus);
    };
  }, [ref, open]);
}
