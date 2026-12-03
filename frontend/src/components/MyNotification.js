import React from 'react';
import API from '../api/API';
import {Link} from 'react-router-dom';
import Axios from 'axios';
import {Button, Modal} from 'react-bootstrap';
import SendMessage from './SendMessage';

class MyNotification extends React.Component{
	state = {
		user_id : '',
		notification_list : [],
		showSendMessageModal: false,
		sendMessageFormKey: 0,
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

	render(){
		const {notification_list} = this.state;
		const getNotificationId = (notification) => {
			const id = Number(notification.notification_id ?? notification.id);
			return Number.isSafeInteger(id) && id > 0 ? id : null;
		};
		return(
				<>
					<div className="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2 mx-3 mt-3 mb-3">
						<h2 className="text-danger mb-0">Messages</h2>
						<Button className="message-send-trigger align-self-end" size="sm" onClick={this.openSendMessageModal}>
							Send message
						</Button>
					</div>
					{notification_list.length === 0 && <p className="notification-empty">No notifications to display.</p>}
					<div className="notification-table-wrap">
						<table className="table notification-table">
							<thead>
								<tr><th>Status</th><th>Author</th><th>Title</th><th>Published</th></tr>
							</thead>
							<tbody>
								{notification_list.map((notification) => {
									const id = getNotificationId(notification);
									return (
										<tr key={id || `${notification.author_id}-${notification.create_date}-${notification.msg_title}`}>
											<td><span className={`notification-status-badge ${notification.status === 'Unread' || notification.status === 'Latest' ? 'is-unread' : ''}`}>{notification.status}</span></td>
											<td>{notification.author_name}</td>
											<td>{id ? <Link className="notification-table-title" to={`/notification/${id}`}>{notification.msg_title}</Link> : notification.msg_title}</td>
											<td>{notification.create_date} {notification.create_time}</td>
										</tr>
									);
								})}
							</tbody>
						</table>
					</div>
					<div className="notification-mobile-list">
						{notification_list.map((notification) => {
							const id = getNotificationId(notification);
							const content = (
								<div className="card notification-mobile-card">
									<div className={notification.status === 'Unread' || notification.status === 'Latest' ? 'unread-msg' : ''}></div>
									<div className="card-body">
										<p>Status: {notification.status}</p>
										<p>Author: {notification.author_name}</p>
										<p>Title: {notification.msg_title}</p>
										<p>Published: {notification.create_date} | {notification.create_time}</p>
									</div>
								</div>
							);
							return (
								<div className="notification-mobile-item" key={id || `${notification.author_id}-${notification.create_date}-${notification.msg_title}`}>
									{id ? <Link to={`/notification/${id}`} className="notification-list-link">{content}</Link> : content}
								</div>
							);
						})}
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
				</>
			);
	}
}
export default MyNotification;