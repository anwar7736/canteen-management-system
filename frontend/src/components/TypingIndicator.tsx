export default function TypingIndicator({
  label,
  className = '',
}: {
  label: string;
  className?: string;
}) {
  return (
    <span role="status" aria-label={label} className={`support-typing-indicator ${className}`}>
      <span className="support-typing-indicator__label">{label}</span>
      <span aria-hidden="true" className="support-typing-indicator__bubble">
        <i className="support-typing-indicator__dot" />
        <i className="support-typing-indicator__dot" />
        <i className="support-typing-indicator__dot" />
      </span>
    </span>
  );
}
