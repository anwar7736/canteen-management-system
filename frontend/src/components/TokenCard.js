import React from 'react';

export default function TokenCard({shopName, name, tokenNo, email, phone, regDate, photo}) {
    return (
        <article className="token-card">
            <header className="token-card-header">
                <div className="token-card-mark" aria-hidden="true">C</div>
                <div>
                    <p className="token-card-eyebrow">Canteen member</p>
                    <h2>{shopName || 'Smart CanteenAI'}</h2>
                </div>
            </header>

            <div className="token-card-profile">
                {photo ? (
                    <img src={photo} className="token-card-photo" alt={`${name || 'Member'} profile`} />
                ) : (
                    <div className="token-card-photo token-card-placeholder" aria-hidden="true">
                        {name ? name.trim().charAt(0).toUpperCase() : 'M'}
                    </div>
                )}
                <div>
                    <p className="token-card-eyebrow">Member name</p>
                    <h3>{name || 'Member'}</h3>
                </div>
            </div>

            <dl className="token-card-details">
                <div>
                    <dt>Email address</dt>
                    <dd>{email || '—'}</dd>
                </div>
                <div>
                    <dt>Phone number</dt>
                    <dd>{phone || '—'}</dd>
                </div>
                <div>
                    <dt>Registration date</dt>
                    <dd>{regDate || '—'}</dd>
                </div>
            </dl>

            <div className="token-number">
                <span>Token number</span>
                <strong>{tokenNo || '—'}</strong>
            </div>
        </article>
    );
}
