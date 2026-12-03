'use client';

import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faMicrophone, faStop } from '@fortawesome/free-solid-svg-icons';
import { useEffect } from 'react';
import { useVoiceToText } from '../lib/use-voice-to-text';

export default function SupportVoiceInput({
  onTranscript,
  disabled = false,
  stopSignal = 0,
}: {
  onTranscript: (transcript: string) => void;
  disabled?: boolean;
  stopSignal?: number;
}) {
  const {
    listening,
    error,
    interimText,
    toggle,
    stop,
  } = useVoiceToText(onTranscript);

  useEffect(() => {
    stop();
  }, [stop, stopSignal]);

  return (
    <>
      <button
        type="button"
        className={`support-messenger-voice ${listening ? 'is-listening' : ''}`}
        onClick={toggle}
        disabled={disabled}
        aria-label={listening ? 'Stop voice input' : 'Start voice input'}
        aria-pressed={listening}
        title={listening ? 'Stop voice input' : 'Speak in Bangla'}
      >
        <FontAwesomeIcon icon={listening ? faStop : faMicrophone} aria-hidden="true" />
      </button>
      {(listening || interimText) && (
        <span className="support-messenger-voice-feedback" role="status">
          {listening ? 'Listening…' : 'Transcribing…'} {interimText}
        </span>
      )}
      {error && <span className="support-messenger-voice-error" role="alert">{error}</span>}
    </>
  );
}
