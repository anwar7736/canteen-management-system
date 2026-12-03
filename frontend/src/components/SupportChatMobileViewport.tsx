'use client';

import { useEffect } from 'react';

const CHAT_INPUT_SELECTOR = '.support-messenger textarea';

export default function SupportChatMobileViewport() {
  useEffect(() => {
    const viewport = window.visualViewport;
    const updateViewport = () => {
      document.documentElement.style.setProperty(
        '--support-visual-viewport-height',
        `${Math.round(viewport?.height ?? window.innerHeight)}px`
      );
      document.documentElement.style.setProperty(
        '--support-visual-viewport-offset',
        `${Math.round(viewport?.offsetTop ?? 0)}px`
      );
    };
    const handleFocusIn = (event: FocusEvent) => {
      if (!(event.target instanceof HTMLElement) || !event.target.matches(CHAT_INPUT_SELECTOR)) return;
      if (!window.matchMedia('(max-width: 760px)').matches) return;

      updateViewport();
      document.body.classList.add('support-chat-keyboard-open');
    };
    const handleFocusOut = () => {
      window.requestAnimationFrame(() => {
        if (document.activeElement instanceof HTMLElement && document.activeElement.matches(CHAT_INPUT_SELECTOR)) return;
        document.body.classList.remove('support-chat-keyboard-open');
      });
    };

    document.addEventListener('focusin', handleFocusIn);
    document.addEventListener('focusout', handleFocusOut);
    viewport?.addEventListener('resize', updateViewport);
    viewport?.addEventListener('scroll', updateViewport);
    window.addEventListener('resize', updateViewport);
    updateViewport();

    return () => {
      document.removeEventListener('focusin', handleFocusIn);
      document.removeEventListener('focusout', handleFocusOut);
      viewport?.removeEventListener('resize', updateViewport);
      viewport?.removeEventListener('scroll', updateViewport);
      window.removeEventListener('resize', updateViewport);
      document.body.classList.remove('support-chat-keyboard-open');
      document.documentElement.style.removeProperty('--support-visual-viewport-height');
      document.documentElement.style.removeProperty('--support-visual-viewport-offset');
    };
  }, []);

  return null;
}
