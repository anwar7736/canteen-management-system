import React from 'react';
import API from '../api/API';
import {Link} from 'react-router-dom';
import Axios from 'axios';
import {Button, Modal} from 'react-bootstrap';
import SendMessage from './SendMessage';
import ResponsiveDataTable from './ResponsiveDataTable';
import RichTextEditor from './RichTextEditor';
import confirmAction from '../utils/confirmAction';
import cogoToast from '../utils/cogoToast';

function hasRichTextContent(value) {
	return value.replace(/<[^>]*>/g, ' ').replace(/&nbsp;|&#160;/gi, ' ').trim().length > 0;
}

class MyNotification extends React.Component{
	state = {
		user_id : '',
		notification_list : [],
		showSendMessageModal: false,
		sendMessageFormKey: 0,
		showEditModal: false,
		editingNotificationId: null,
		editingTitle: '',
		editingBody: '',
		editErrors: {},
		editBusy: false,
	}
	componentDidMount(){
		 const user_id = localStorage.getItem('id');
		 this.setState({user_id: user_id});
		 this.loadNotifications(user_id);
	}

	loadNotifications = (userId = this.state.user_id) => {
		if (!userId) return;
		Axios.get(API.GetSelfNotification + "/" + userId)
		 .then(res=>{
		 	this.setState({notification_list : res.data});
		 })
		 .catch(err=>{
		 	
		 })
	}

	handleMessageSent = () => {
		this.setState({showSendMessageModal: false});
		this.loadNotifications();
	}

	openSendMessageModal = () => {
		this.setState((state) => ({
			showSendMessageModal: true,
			sendMessageFormKey: state.sendMessageFormKey + 1,
		}));
	}

	openEditNotification = (notification) => {
		const id = Number(notification.notification_id ?? notification.id);
		if (!Number.isSafeInteger(id) || id < 1) return;
		this.setState({
			showEditModal: true,
			editingNotificationId: id,
			editingTitle: notification.msg_title || '',
			editingBody: notification.msg_body || '',
			editErrors: {},
		});
	}

	saveNotification = () => {
		const {editingNotificationId, editingTitle, editingBody} = this.state;
		const errors = {};
		if (!editingTitle.trim()) errors.msg_title = 'Enter a message title.';
		if (!hasRichTextContent(editingBody)) errors.msg_body = 'Enter your message.';
		this.setState({editErrors: errors});
		if (Object.keys(errors).length || !editingNotificationId) return;

		this.setState({editBusy: true});
		Axios.patch(API.EditOwnNotification + editingNotificationId, {
			msg_title: editingTitle,
			msg_body: editingBody,
		}).then(() => {
			cogoToast.success('Message has been updated.');
			this.setState({showEditModal: false, editBusy: false});
			this.loadNotifications();
		}).catch(() => {
			this.setState({editBusy: false});
			cogoToast.error('The message could not be updated.');
		});
	}

	deleteNotification = async (notification) => {
		const confirmed = await confirmAction({
			title: 'Delete this message?',
			text: 'This action cannot be undone.',
			confirmButtonText: 'Delete message',
		});
		if (!confirmed) return;
		const id = Number(notification.notification_id ?? notification.id);
		if (!Number.isSafeInteger(id) || id < 1) return;

		Axios.delete(API.DeleteOwnNotification + id)
			.then(() => {
				cogoToast.success('Message has been deleted.');
				this.loadNotifications();
			})
			.catch(() => cogoToast.error('The message could not be deleted.'));
	}

	render(){
		const {notification_list} = this.state;
		const getNotificationId = (notification) => {
			const id = Number(notification.notification_id ?? notification.id);
			return Number.isSafeInteger(id) && id > 0 ? id : null;
		};
		const columns = [
			{
				name: 'Status',
				selector: row => row.status || '',
				sortable: true,
				format: row => (
					<span className={`notification-status-badge ${row.status === 'Unread' || row.status === 'Latest' ? 'is-unread' : ''}`}>
						{row.status}
					</span>
				),
			},
			{
				name: 'Author',
				selector: row => row.author_name || '',
				sortable: true,
			},
			{
				name: 'Title',
				selector: row => row.msg_title || '',
				sortable: true,
				format: row => {
					const id = getNotificationId(row);
					return id
						? <Link className="notification-table-title" to={`/notification/${id}`}>{row.msg_title}</Link>
						: row.msg_title;
				},
			},
			{
				name: 'Published',
				selector: row => `${row.create_date || ''} ${row.create_time || ''}`.trim(),
				sortable: true,
			},
			{
				name: 'Actions',
				width: '112px',
				cell: row => (
					<div className="table-action-group">
						<button type="button" onClick={() => this.openEditNotification(row)} className="table-action-button table-action-success" title="Edit message" aria-label="Edit message">
							<i className="fa fa-edit"/>
						</button>
						<button type="button" onClick={() => void this.deleteNotification(row)} className="table-action-button table-action-danger" title="Delete message" aria-label="Delete message">
							<i className="fa fa-trash-alt"/>
						</button>
					</div>
				),
			},
		];
		return(
				<>
					<div className="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2 mx-3 mt-3 mb-3">
						<h2 className="text-danger mb-0">Messages</h2>
						<Button className="message-send-trigger align-self-end" size="sm" onClick={this.openSendMessageModal}>
							Send message
						</Button>
					</div>
					<div className="notification-table-wrap">
						<ResponsiveDataTable
							columns={columns}
							data={notification_list}
							keyField="id"
							paginationPerPage={5}
							paginationRowsPerPageOptions={[5, 10, 20, 50]}
							noDataComponent="No notifications to display."
						/>
					</div>
					<Modal
						show={this.state.showSendMessageModal}
						onHide={() => this.setState({showSendMessageModal: false})}
						centered
					>
						<Modal.Header closeButton>
							<Modal.Title>Send message to admin</Modal.Title>
						</Modal.Header>
						<Modal.Body>
							<SendMessage
								key={this.state.sendMessageFormKey}
								inModal
								onSuccess={this.handleMessageSent}
							/>
						</Modal.Body>
					</Modal>
					<Modal show={this.state.showEditModal} onHide={() => !this.state.editBusy && this.setState({showEditModal: false})} centered>
						<Modal.Header closeButton>
							<Modal.Title>Edit sent message</Modal.Title>
						</Modal.Header>
						<Modal.Body>
							<label className="form-label" htmlFor="member-message-title">Title</label>
							<input
								id="member-message-title"
								className={`form-control ${this.state.editErrors.msg_title ? 'is-invalid' : ''}`}
								value={this.state.editingTitle}
								onChange={(event) => this.setState({
									editingTitle: event.target.value,
									editErrors: {...this.state.editErrors, msg_title: ''},
								})}
								maxLength={255}
							/>
							{this.state.editErrors.msg_title && <p className="field-error" role="alert">{this.state.editErrors.msg_title}</p>}
							<label className="form-label mt-3" htmlFor="member-message-body">Message</label>
							<RichTextEditor
								id="member-message-body"
								value={this.state.editingBody}
								invalid={Boolean(this.state.editErrors.msg_body)}
								onChange={(value) => this.setState({
									editingBody: value,
									editErrors: {...this.state.editErrors, msg_body: ''},
								})}
							/>
							{this.state.editErrors.msg_body && <p className="field-error" role="alert">{this.state.editErrors.msg_body}</p>}
						</Modal.Body>
						<Modal.Footer>
							<Button variant="outline-secondary" disabled={this.state.editBusy} onClick={() => this.setState({showEditModal: false})}>Cancel</Button>
							<Button variant="success" disabled={this.state.editBusy} onClick={this.saveNotification}>
								{this.state.editBusy ? 'Saving…' : 'Save changes'}
							</Button>
						</Modal.Footer>
					</Modal>
				</>
			);
	}
}
export default MyNotification;