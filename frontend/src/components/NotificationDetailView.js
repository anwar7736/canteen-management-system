import React, {useEffect, useMemo, useState} from 'react';
import {Link, useParams} from 'react-router-dom';
import Axios from 'axios';
import API from '../api/API';
import {getFormError} from '../utils/formValidation';
import sanitizeRichText from '../utils/sanitizeRichText';

export default function NotificationDetailView({backTo}) {
    const {notificationId} = useParams();
    const [notification, setNotification] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const safeBody = useMemo(
        () => sanitizeRichText(notification?.msg_body || ''),
        [notification?.msg_body]
    );

    useEffect(() => {
        let active = true;
        if (!/^[1-9]\d*$/.test(String(notificationId || ''))) {
            setNotification(null);
            setError('Notification not found.');
            setLoading(false);
            return () => {
                active = false;
            };
        }
        setLoading(true);
        setNotification(null);
        setError('');

        Axios.get(`${API.GetNotificationDetail}${notificationId}`)
            .then((response) => {
                if (active) setNotification(response.data);
            })
            .catch((reason) => {
                if (active) setError(getFormError(reason));
            })
            .finally(() => {
                if (active) setLoading(false);
            });

        return () => {
            active = false;
        };
    }, [notificationId]);

    if (loading) {
        return <p className="notification-detail-status" role="status">Loading notification…</p>;
    }

    if (error || !notification) {
        return (
            <section className="notification-detail-shell">
                <p className="field-error" role="alert">{error || 'Notification not found.'}</p>
                <Link to={backTo} className="btn btn-outline-secondary">Back to notifications</Link>
            </section>
        );
    }

    return (
        <section className="notification-detail-shell">
            <Link to={backTo} className="btn btn-sm btn-outline-secondary mb-3">
                Back to notifications
            </Link>
            <article className="notification-detail-card">
                <header className="notification-detail-header">
                    <p className="notification-detail-eyebrow">Notification details</p>
                    <h1>{notification.msg_title}</h1>
                    <div className="notification-detail-meta">
                        <span>From {notification.author_name}</span>
                        <time>
                            {notification.create_date} · {notification.create_time}
                        </time>
                        {notification.status && <span>Status: {notification.status}</span>}
                    </div>
                </header>
                <div
                    className="notification-detail-body"
                    dangerouslySetInnerHTML={{__html: safeBody}}
                />
            </article>
        </section>
    );
}
