import React from 'react';
import API from '../api/API';
import {Link} from 'react-router-dom';
import Axios from 'axios';
import {Button, Modal} from 'react-bootstrap';
import SendMessage from './SendMessage';
import ResponsiveDataTable from './ResponsiveDataTable';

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
				</>
			);
	}
}
export default MyNotification;