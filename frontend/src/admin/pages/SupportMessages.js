import React, {Component, useEffect} from 'react';
import Axios from 'axios';
import SideBar from '../components/SideBar';
import API from '../api/api';
import {getFormError} from '../../utils/formValidation';
import {useSupportRealtime} from '../../lib/support-realtime';
import TypingIndicator from '../../components/TypingIndicator';

function SupportRealtimeListener({channels, onMessage, onTyping, onStatus}) {
    const status = useSupportRealtime(channels, onMessage, onTyping);
    useEffect(() => onStatus(status), [onStatus, status]);
    return null;
}

class SupportMessages extends Component {
    state = {
        conversations: [],
        activeConversation: null,
        selectedId: null,
        subject: '',
        firstMessage: '',
        reply: '',
        loadingList: true,
        loadingConversation: false,
        saving: false,
        composing: false,
        error: '',
        fieldErrors: {},
        typingByConversation: {},
        realtimeStatus: 'disabled',
    };
    typingTimers = new Map();
    typingIdleTimer = null;
    lastTypingSentAt = 0;
    typingConversationId = null;

    componentDidMount() {
        this.loadConversations();
    }

    componentWillUnmount() {
        this.stopTyping();
        this.typingTimers.forEach((timer) => clearTimeout(timer));
        this.typingTimers.clear();
    }

    handleRealtimeMessage = (event) => {
        this.loadConversations();
        if (event.conversation_id === this.state.selectedId) {
            Axios.get(`${API.SupportConversations}/${event.conversation_id}`)
                .then(({data}) => this.setState({activeConversation: data}))
                .catch((error) => this.setState({
                    error: getFormError(error, 'Unable to refresh this conversation.'),
                }));
        }
    };

    handleRealtimeTyping = (event) => {
        if (event.author_role === 'admin') return;

        const existingTimer = this.typingTimers.get(event.conversation_id);
        if (existingTimer) clearTimeout(existingTimer);
        this.typingTimers.delete(event.conversation_id);
        if (!event.is_typing) {
            this.clearTypingIndicator(event.conversation_id);
            return;
        }

        this.setState((state) => ({
            typingByConversation: {...state.typingByConversation, [event.conversation_id]: true},
        }));
        this.typingTimers.set(event.conversation_id, setTimeout(
            () => this.clearTypingIndicator(event.conversation_id),
            5000
        ));
    };

    clearTypingIndicator = (conversationId) => {
        this.setState((state) => {
            const typingByConversation = {...state.typingByConversation};
            delete typingByConversation[conversationId];
            return {typingByConversation};
        });
        this.typingTimers.delete(conversationId);
    };

    setRealtimeStatus = (realtimeStatus) => {
        this.setState({realtimeStatus}, () => {
            if (realtimeStatus !== 'connected') this.stopTyping();
        });
    };

    sendTypingStatus = (conversationId, isTyping) => {
        if (!conversationId || this.state.realtimeStatus !== 'connected') return;
        Axios.post(`${API.SupportConversations}/${conversationId}/typing`, {is_typing: isTyping})
            .catch((error) => console.error('Unable to broadcast support typing status:', error));
    };

    markTyping = () => {
        const conversationId = this.state.selectedId;
        if (!conversationId || this.state.realtimeStatus !== 'connected') return;
        if (this.typingConversationId !== conversationId) {
            this.stopTyping();
            this.typingConversationId = conversationId;
            this.lastTypingSentAt = 0;
        }
        if (Date.now() - this.lastTypingSentAt >= 4000) {
            this.lastTypingSentAt = Date.now();
            this.sendTypingStatus(conversationId, true);
        }
        if (this.typingIdleTimer) clearTimeout(this.typingIdleTimer);
        this.typingIdleTimer = setTimeout(() => this.stopTyping(conversationId), 1400);
    };

    stopTyping = (conversationId = this.typingConversationId) => {
        if (this.typingIdleTimer) clearTimeout(this.typingIdleTimer);
        this.typingIdleTimer = null;
        if (this.lastTypingSentAt > 0 && conversationId) {
            this.sendTypingStatus(conversationId, false);
        }
        this.lastTypingSentAt = 0;
        this.typingConversationId = null;
    };

    loadConversations = () => {
        Axios.get(API.SupportConversations)
            .then(({data}) => this.setState({conversations: data.data || [], loadingList: false}))
            .catch((error) => this.setState({
                loadingList: false,
                error: getFormError(error, 'Unable to load platform support messages.'),
            }));
    };

    openConversation = (id) => {
        this.stopTyping();
        this.setState({selectedId: id, composing: false, loadingConversation: true, error: '', fieldErrors: {}});
        Axios.get(`${API.SupportConversations}/${id}`)
            .then(({data}) => this.setState({activeConversation: data, loadingConversation: false}))
            .catch((error) => this.setState({
                activeConversation: null,
                loadingConversation: false,
                error: getFormError(error, 'Unable to load this conversation.'),
            }));
    };

    startConversation = () => {
        this.stopTyping();
        this.setState({
            activeConversation: null,
            selectedId: null,
            composing: true,
            subject: '',
            firstMessage: '',
            error: '',
            fieldErrors: {},
        });
    };

    createConversation = (event) => {
        event.preventDefault();
        const {subject, firstMessage} = this.state;
        const fieldErrors = {};
        if (!subject.trim()) fieldErrors.subject = 'Enter a subject.';
        if (!firstMessage.trim()) fieldErrors.firstMessage = 'Enter a message.';
        this.setState({fieldErrors, error: ''});
        if (Object.keys(fieldErrors).length) return;

        this.setState({saving: true, error: ''});
        Axios.post(API.SupportConversations, {subject: subject.trim(), body: firstMessage.trim()})
            .then(({data}) => {
                this.setState({
                    activeConversation: data,
                    selectedId: data.id,
                    composing: false,
                    subject: '',
                    firstMessage: '',
                    saving: false,
                });
                this.loadConversations();
            })
            .catch((error) => this.setState({
                saving: false,
                error: getFormError(error, 'Unable to send your message.'),
            }));
    };

    sendReply = (event) => {
        event.preventDefault();
        const {activeConversation, reply} = this.state;
        if (!activeConversation) return;
        const fieldErrors = reply.trim() ? {} : {reply: 'Enter a reply before sending.'};
        this.setState({fieldErrors, error: ''});
        if (Object.keys(fieldErrors).length) return;

        this.setState({saving: true, error: ''});
        this.stopTyping();
        Axios.post(`${API.SupportConversations}/${activeConversation.id}/messages`, {body: reply.trim()})
            .then(({data}) => {
                this.setState({activeConversation: data, reply: '', saving: false});
                this.loadConversations();
            })
            .catch((error) => this.setState({
                saving: false,
                error: getFormError(error, 'Unable to send your reply.'),
            }));
    };

    render() {
        const {
            conversations, activeConversation, selectedId, subject, firstMessage, reply,
            loadingList, loadingConversation, saving, composing, error, fieldErrors,
            typingByConversation,
        } = this.state;
        const conversationIds = new Set(conversations.map((conversation) => conversation.id));
        if (selectedId !== null) conversationIds.add(selectedId);
        const realtimeChannels = [...conversationIds].map((id) => `support-conversations.${id}`);

        return (
            <SideBar title="Platform support">
                <SupportRealtimeListener
                    channels={realtimeChannels}
                    onMessage={this.handleRealtimeMessage}
                    onTyping={this.handleRealtimeTyping}
                    onStatus={this.setRealtimeStatus}
                />
                <section className="container-fluid py-4">
                    <div className="mb-4">
                        <h1 className="h3">Contact platform support</h1>
                        <p className="text-muted mb-0">Start a conversation with the platform team or continue a previous one.</p>
                    </div>
                    {error && <p className="field-error" role="alert">{error}</p>}
                    <div className="row g-3">
                        <aside className="col-lg-4">
                            <div className="card h-100">
                                <div className="card-header d-flex align-items-center justify-content-between gap-2">
                                    <strong>Your conversations</strong>
                                    <button type="button" className="btn btn-sm btn-success" onClick={this.startConversation}>
                                        New message
                                    </button>
                                </div>
                                <div className="list-group list-group-flush">
                                    {loadingList ? <p className="p-3 mb-0 text-muted">Loading conversations…</p> : (
                                        conversations.map((conversation) => (
                                            <button
                                                type="button"
                                                key={conversation.id}
                                                onClick={() => this.openConversation(conversation.id)}
                                                className={`list-group-item list-group-item-action ${selectedId === conversation.id ? 'active' : ''}`}
                                            >
                                                <span className="d-block fw-semibold">{conversation.subject}</span>
                                                <small>{conversation.messages_count} message(s) · {conversation.status}</small>
                                                {typingByConversation[conversation.id] && (
                                                    <TypingIndicator
                                                        label="Platform support is typing"
                                                        className="mt-1 text-xs text-success"
                                                    />
                                                )}
                                            </button>
                                        ))
                                    )}
                                    {!loadingList && conversations.length === 0 && (
                                        <p className="p-3 mb-0 text-muted">No support conversations yet.</p>
                                    )}
                                </div>
                            </div>
                        </aside>
                        <div className="col-lg-8">
                            <div className="card h-100">
                                {composing ? (
                                    <form noValidate onSubmit={this.createConversation}>
                                        <div className="card-header fw-semibold">New support conversation</div>
                                        <div className="card-body">
                                            <label className="form-label" htmlFor="support-subject">Subject</label>
                                            <input
                                                id="support-subject"
                                                className={`form-control mb-1 ${fieldErrors.subject ? 'is-invalid' : ''}`}
                                                maxLength={255}
                                                value={subject}
                                                onChange={(event) => this.setState({
                                                    subject: event.target.value,
                                                    error: '',
                                                    fieldErrors: {...this.state.fieldErrors, subject: ''},
                                                })}
                                                aria-invalid={Boolean(fieldErrors.subject)}
                                                aria-describedby={fieldErrors.subject ? 'support-subject-error' : undefined}
                                                required
                                            />
                                            {fieldErrors.subject && <p id="support-subject-error" className="field-error" role="alert">{fieldErrors.subject}</p>}
                                            <label className="form-label" htmlFor="support-first-message">Message</label>
                                            <textarea
                                                id="support-first-message"
                                                className={`form-control ${fieldErrors.firstMessage ? 'is-invalid' : ''}`}
                                                rows={6}
                                                maxLength={20000}
                                                value={firstMessage}
                                                onChange={(event) => this.setState({
                                                    firstMessage: event.target.value,
                                                    error: '',
                                                    fieldErrors: {...this.state.fieldErrors, firstMessage: ''},
                                                })}
                                                aria-invalid={Boolean(fieldErrors.firstMessage)}
                                                aria-describedby={fieldErrors.firstMessage ? 'support-first-message-error' : undefined}
                                                required
                                            />
                                            {fieldErrors.firstMessage && <p id="support-first-message-error" className="field-error" role="alert">{fieldErrors.firstMessage}</p>}
                                        </div>
                                        <div className="card-footer text-end">
                                            <button className="btn btn-success" type="submit" disabled={saving}>
                                                {saving ? 'Sending…' : 'Send to platform support'}
                                            </button>
                                        </div>
                                    </form>
                                ) : loadingConversation ? (
                                    <p className="card-body text-muted">Loading conversation…</p>
                                ) : activeConversation ? (
                                    <>
                                        <div className="card-header">
                                            <strong>{activeConversation.subject}</strong>
                                            <span className="ms-2 badge text-bg-secondary">{activeConversation.status}</span>
                                            {typingByConversation[activeConversation.id] && (
                                                <div className="mt-1">
                                                    <TypingIndicator
                                                        label="Platform support is typing"
                                                        className="text-xs text-success"
                                                    />
                                                </div>
                                            )}
                                        </div>
                                        <div className="card-body d-flex flex-column gap-3" style={{maxHeight: '55vh', overflowY: 'auto'}}>
                                            {(activeConversation.messages || []).map((message) => (
                                                <article key={message.id} className="rounded border p-3">
                                                    <div className="d-flex justify-content-between gap-2 mb-2">
                                                        <strong>{message.author_role === 'platform_admin' ? 'Platform support' : 'Canteen admin'}</strong>
                                                        <small className="text-muted">{message.created_at}</small>
                                                    </div>
                                                    <p className="mb-0" style={{whiteSpace: 'pre-wrap'}}>{message.body}</p>
                                                </article>
                                            ))}
                                        </div>
                                        <form noValidate onSubmit={this.sendReply}>
                                            <div className="card-body border-top">
                                                <label className="form-label" htmlFor="support-reply">Reply</label>
                                                <textarea
                                                    id="support-reply"
                                                    className={`form-control ${fieldErrors.reply ? 'is-invalid' : ''}`}
                                                    rows={3}
                                                    maxLength={20000}
                                                    value={reply}
                                                    onChange={(event) => {
                                                        const value = event.target.value;
                                                        this.setState({
                                                            reply: value,
                                                            error: '',
                                                            fieldErrors: {...this.state.fieldErrors, reply: ''},
                                                        }, () => value.trim() ? this.markTyping() : this.stopTyping());
                                                    }}
                                                    aria-invalid={Boolean(fieldErrors.reply)}
                                                    aria-describedby={fieldErrors.reply ? 'support-reply-error' : undefined}
                                                    required
                                                />
                                                {fieldErrors.reply && <p id="support-reply-error" className="field-error" role="alert">{fieldErrors.reply}</p>}
                                            </div>
                                            <div className="card-footer text-end">
                                                <button className="btn btn-success" type="submit" disabled={saving}>
                                                    {saving ? 'Sending…' : 'Send reply'}
                                                </button>
                                            </div>
                                        </form>
                                    </>
                                ) : (
                                    <div className="card-body d-flex align-items-center justify-content-center text-muted">
                                        Select a conversation or start a new message.
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </section>
            </SideBar>
        );
    }
}

export default SupportMessages;
