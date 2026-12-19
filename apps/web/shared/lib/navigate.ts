/**
 * A full page load, on purpose: after signing in, signing out or losing the session the next page must start with the
 * new cookies and without any client state of the previous session (query cache, timers), which a soft navigation
 * would keep.
 */
export function hardNavigate(path: string): void {
  window.location.assign(path);
}
