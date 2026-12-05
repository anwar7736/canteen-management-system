export type SupportMessagePreview = {
  author_role: string;
  body: string;
  created_at: string;
  deleted_for_everyone_at?: string | null;
};

export function getChatInitials(name?: string | null): string {
  const initials = (name || 'Support')
    .trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((part) => part.charAt(0))
    .join('')
    .toUpperCase();

  return initials || 'S';
}

export function formatChatTime(value?: string | null): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';

  return date.toDateString() === new Date().toDateString()
    ? date.toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'})
    : date.toLocaleDateString([], {month: 'short', day: 'numeric'});
}

export function formatMessageTime(value: string): string {
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? ''
    : date.toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'});
}

export function formatMessageDay(value: string): string {
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? ''
    : date.toLocaleDateString([], {weekday: 'long', month: 'short', day: 'numeric'});
}

export function getChatPreview(
  message: SupportMessagePreview | null | undefined,
  currentRole: string
): string {
  if (!message) return 'No messages yet';
  if (message.deleted_for_everyone_at) {
    return `${message.author_role === currentRole ? 'You: ' : ''}This message was deleted`;
  }
  if (!message.body) return 'No messages yet';

  return `${message.author_role === currentRole ? 'You: ' : ''}${message.body}`;
}
