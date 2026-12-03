export default function SupportMessageReceipt({isRead}: {isRead: boolean}) {
  return (
    <span
      role="img"
      aria-label={isRead ? 'Seen' : 'Sent'}
      title={isRead ? 'Seen' : 'Sent'}
      className={`support-messenger-receipt ${isRead ? 'is-read' : ''}`}
    >
      {isRead ? '✓✓' : '✓'}
    </span>
  );
}
