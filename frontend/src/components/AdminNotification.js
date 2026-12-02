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
		try {
			await this.changeStatus(id);
		} catch (error) {
			cogoToast.error('Could not mark the notification as read.');
		}
		this.props.navigate(`/notification/${id}`, {state: {backTo: '/admin_notification'}});
	}

	render(){
		const {notification_list} = this.state;
		const notification_item = notification_list.map((notification)=>{
			return (
					<div className="row m-2 animated zoomIn" key={notification.notification_id}>
						<div class="col-md-6 offset-md-3">
							<Link
								to={{
									pathname: `/notification/${notification.notification_id}`,
								}}
								state={{backTo: '/admin_notification'}}
								className="notification-list-link"
								onClick={(event) => this.openNotification(event, notification.notification_id)}
							>
								<div className="card">
									<div className={notification.status === 'Unread' || notification.status === 'Latest' ? 'unread-msg' : ''}></div>
									<div className="card-body">
										<p className="text-dark">Status : {notification.status}</p>
										<p className="text-success">Author : {notification.author_name}</p>
										<p className="text-danger">Title : {notification.msg_title}</p>
										<p className="text-muted">Published Date &amp; Time : {notification.create_date} | {notification.create_time}</p>
									</div>
								</div>
							</Link>
						</div>
					</div>
	

				);
		})
		return(
				<>
					<h2 className="text-center m-3 text-danger">All Notification From Admin</h2>
					{notification_item}
				</>
			);
	}
}

export default function AdminNotification() {
	const navigate = useNavigate();
	return <AdminNotificationContent navigate={navigate}/>;
}