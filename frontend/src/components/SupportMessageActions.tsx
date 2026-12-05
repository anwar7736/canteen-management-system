'use client';

import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faCheck, faPen, faXmark } from '@fortawesome/free-solid-svg-icons';

export default function SupportMessageActions({
  editing,
  disabled,
  onEdit,
  onSave,
  onCancel,
}: {
  editing: boolean;
  disabled: boolean;
  onEdit: () => void;
  onSave: () => void;
  onCancel: () => void;
}) {
  return (
    <div className="support-messenger-message-actions">
      {editing ? (
        <>
          <button type="button" onClick={onSave} disabled={disabled} aria-label="Save message" title="Save message">
            <FontAwesomeIcon icon={faCheck} aria-hidden="true" />
          </button>
          <button type="button" onClick={onCancel} disabled={disabled} aria-label="Cancel editing" title="Cancel editing">
            <FontAwesomeIcon icon={faXmark} aria-hidden="true" />
          </button>
        </>
      ) : (
        <button type="button" onClick={onEdit} disabled={disabled} aria-label="Edit message" title="Edit message">
          <FontAwesomeIcon icon={faPen} aria-hidden="true" />
        </button>
      )}
    </div>
  );
}
