import React, {Component} from 'react';
import Axios from 'axios';
import SideBar from '../components/SideBar';
import API from '../api/api';
import {getFormError} from '../../utils/formValidation';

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
    };

    componentDidMount() {
        this.loadConversations();
    }

    loadConversations = () => {
        Axios.get(API.SupportConversations)
            .then(({data}) => this.setState({conversations: data.data || [], loadingList: false}))
            .catch((error) => this.setState({
                loadingList: false,
                error: getFormError(error, 'Unable to load platform support messages.'),
            }));
    };

    openConversation = (id) => {
        this.setState({selectedId: id, composing: false, loadingConversation: true, error: ''});
        Axios.get(`${API.SupportConversations}/${id}`)
            .then(({data}) => this.setState({activeConversation: data, loadingConversation: false}))
            .catch((error) => this.setState({
                activeConversation: null,
                loadingConversation: false,
                error: getFormError(error, 'Unable to load this conversation.'),
            }));
    };

    startConversation = () => {
        this.setState({
            activeConversation: null,
            selectedId: null,
            composing: true,
            subject: '',
            firstMessage: '',
            error: '',
        });
    };

    createConversation = (event) => {
        event.preventDefault();
        const {subject, firstMessage} = this.state;
        if (!subject.trim() || !firstMessage.trim()) {
            this.setState({error: 'Enter a subject and message.'});
            return;
        }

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
        if (!activeConversation || !reply.trim()) {
            this.setState({error: 'Enter a reply before sending.'});
            return;
        }

        this.setState({saving: true, error: ''});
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
            loadingList, loadingConversation, saving, composing, error,
        } = this.state;

        return (
            <SideBar title="Platform support">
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
                                    <form onSubmit={this.createConversation}>
                                        <div className="card-header fw-semibold">New support conversation</div>
                                        <div className="card-body">
                                            <label className="form-label" htmlFor="support-subject">Subject</label>
                                            <input
                                                id="support-subject"
                                                className="form-control mb-3"
                                                maxLength={255}
                                                value={subject}
                                                onChange={(event) => this.setState({subject: event.target.value, error: ''})}
                                                required
                                            />
                                            <label className="form-label" htmlFor="support-first-message">Message</label>
                                            <textarea
                                                id="support-first-message"
                                                className="form-control"
                                                rows={6}
                                                maxLength={20000}
                                                value={firstMessage}
                                                onChange={(event) => this.setState({firstMessage: event.target.value, error: ''})}
                                                required
                                            />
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
                                        <form onSubmit={this.sendReply}>
                                            <div className="card-body border-top">
                                                <label className="form-label" htmlFor="support-reply">Reply</label>
                                                <textarea
                                                    id="support-reply"
                                                    className="form-control"
                                                    rows={3}
                                                    maxLength={20000}
                                                    value={reply}
                                                    onChange={(event) => this.setState({reply: event.target.value, error: ''})}
                                                    required
                                                />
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
