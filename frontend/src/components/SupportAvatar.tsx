import { getChatInitials } from '../lib/support-chat-ui';

type SupportAvatarProps = {
  name: string;
  photo?: string | null;
  className?: string;
};

export default function SupportAvatar({name, photo, className = ''}: SupportAvatarProps) {
  return (
    <span className={`support-messenger-avatar ${className}`} aria-hidden="true">
      {photo && (
        <img
          src={photo}
          alt=""
          onError={(event) => {
            event.currentTarget.style.display = 'none';
          }}
        />
      )}
      <span className="support-messenger-avatar-initials">{getChatInitials(name)}</span>
    </span>
  );
}
