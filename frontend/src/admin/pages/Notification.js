import React, {Component} from 'react';
import cogoToast from '../../utils/cogoToast';
import API from './../api/api';
import {Link, useNavigate} from 'react-router-dom';
import Axios from 'axios';
import SideBar from '../components/SideBar';

class NotificationContent extends React.Component{
	state = {
		user_id : '',
		notification_list : [],
	}
	componentDidMount(){
		 const user_id = localStorage.getItem('id');
		 this.setState({user_id: user_id});
		 Axios.get(API.GetAdminNotificationByUser + user_id)
		 .then(res=>{
		 	this.setState({notification_list : res.data});
		 })
		 .catch(err=>{
		 	cogoToast.error('Something went wrong!');
		 })
	}

	changeStatus=async (id, status)=>{
		const {user_id} = this.state;
		const notification_id = id;
		if(status !== 'Read')
		{
		 await Axios.get(API.SetReadStatus + user_id + "/" + notification_id);
			this.setState(({notification_list}) => ({
					notification_list: notification_list.map(notification =>
						notification.notification_id === id ? {...notification, status: 'Read'} : notification
					),
				}));
		}
	}

	openNotification=async (event, id, status)=>{
		if(status === 'Read') return;
		event.preventDefault();
		try {
			await this.changeStatus(id, status);
		} catch (error) {
			cogoToast.error('Could not mark the notification as read.');
		}
		this.props.navigate(`/admin/notification/${id}`);
	}

	removeNotification=(id)=>{
		 Axios.get(API.DeleteNotification + id)
		 .then(res=>{
		 		this.componentDidMount();
		 })
		 .catch(err=>{
		 	
		 })
	

	}
	render(){
		const {notification_list} = this.state;
		const notification_item = notification_list.map((notification)=>{
			return (
					<div className="row m-2 animated zoomIn" key={notification.notification_id}>
						<div class="col-md-6 offset-md-3">
							<div className="card">
								<div className={notification.status === 'Unread' || notification.status === 'Latest' ? 'unread-msg' : ''}></div>
								<div className="card-body">
									<Link
										to={`/admin/notification/${notification.notification_id}`}
										className="notification-list-link"
										onClick={(event) => this.openNotification(
											event,
											notification.notification_id,
											notification.status
										)}
									>
										<p className="text-dark">Status : {notification.status}</p>
										<p className="text-success">Author : {notification.author_name}</p>
										<p className="text-danger">Title : {notification.msg_title}</p>
										<p className="text-muted">Published Date &amp; Time : {notification.create_date} | {notification.create_time}</p>
									</Link>
									<button onClick={this.removeNotification.bind(this, notification.notification_id)} className="btn btn-sm btn-danger">Remove</button>
								</div>
							</div>
						</div>
					</div>
	

				);
		})
		return(
				<>
				<SideBar title="Notification">
					<h2 className="text-center m-3 text-danger">All Notification From Customer</h2>
					{notification_item}
				</SideBar>
				</>
			);
	}
}

export default function Notification() {
	const navigate = useNavigate();
	return <NotificationContent navigate={navigate}/>;
}