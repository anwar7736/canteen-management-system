export default function TypingIndicator({
  label,
  className = '',
}: {
  label: string;
  className?: string;
}) {
  return (
    <span role="status" aria-label={label} className={`inline-flex items-center gap-2 ${className}`}>
      <span>{label}</span>
      <span aria-hidden="true" className="inline-flex items-center gap-1">
        <i className="h-1.5 w-1.5 animate-bounce rounded-full bg-current [animation-delay:-.24s] motion-reduce:animate-none" />
        <i className="h-1.5 w-1.5 animate-bounce rounded-full bg-current [animation-delay:-.12s] motion-reduce:animate-none" />
        <i className="h-1.5 w-1.5 animate-bounce rounded-full bg-current motion-reduce:animate-none" />
      </span>
    </span>
  );
}
