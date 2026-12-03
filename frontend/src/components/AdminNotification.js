import React, {Component} from 'react';
import cogoToast from '../utils/cogoToast';
import API from '../api/API';
import {Link, useNavigate} from 'react-router-dom';
import Axios from 'axios';

class AdminNotificationContent extends React.Component{
	state = {
		user_id : '',
		notification_list : [],
	}
	componentDidMount(){
		 const user_id = localStorage.getItem('id');
		 this.setState({user_id: user_id});
		 Axios.get(API.GetAdminNotification + "/" + user_id)
		 .then(res=>{
		 	this.setState({notification_list : res.data});
		 })
		 .catch(err=>{
		 	
		 })
	}

	changeStatus=async (id)=>{
		const {user_id} = this.state;
		const notification_id = id;
		await Axios.get(API.SetReadStatus + "/" + user_id + "/" + notification_id);
		this.setState(({notification_list}) => ({
			notification_list: notification_list.map(notification =>
				notification.notification_id === id ? {...notification, status: 'Read'} : notification
			),
		}));
	}

	openNotification=async (event, id)=>{
		event.preventDefault();
		if (!Number.isSafeInteger(Number(id)) || Number(id) <= 0) {
			cogoToast.error('This notification is unavailable.');
			return;
		}
		try {
			await this.changeStatus(id);
		} catch (error) {
			cogoToast.error('Could not mark the notification as read.');
		}
		this.props.navigate(`/notification/${id}`, {state: {backTo: '/admin_notification'}});
	}

	render(){
		const {notification_list} = this.state;
		const getNotificationId = (notification) => {
			const id = Number(notification.notification_id);
			return Number.isSafeInteger(id) && id > 0 ? id : null;
		};
		const notificationLink = (notification, id, child) => id ? (
			<Link
				to={`/notification/${id}`}
				state={{backTo: '/admin_notification'}}
				className="notification-list-link"
				onClick={(event) => this.openNotification(event, id)}
			>
				{child}
			</Link>
		) : child;
		return(
				<>
					<h2 className="text-center m-3 text-danger">All Notification From Admin</h2>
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
										<tr key={id || `${notification.create_date}-${notification.msg_title}`}>
											<td><span className={`notification-status-badge ${notification.status === 'Unread' || notification.status === 'Latest' ? 'is-unread' : ''}`}>{notification.status}</span></td>
											<td>{notification.author_name}</td>
											<td>{notificationLink(notification, id, <span className="notification-table-title">{notification.msg_title}</span>)}</td>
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
							return <div className="notification-mobile-item" key={id || `${notification.create_date}-${notification.msg_title}`}>{notificationLink(notification, id, content)}</div>;
						})}
					</div>
				</>
			);
	}
}

export default function AdminNotification() {
	const navigate = useNavigate();
	return <AdminNotificationContent navigate={navigate}/>;
}