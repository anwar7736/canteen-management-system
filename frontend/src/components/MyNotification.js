import React from 'react';
import API from '../api/API';
import {Link} from 'react-router-dom';
import Axios from 'axios';

class MyNotification extends React.Component{
	state = {
		user_id : '',
		notification_list : [],
	}
	componentDidMount(){
		 const user_id = localStorage.getItem('id');
		 this.setState({user_id: user_id});
		 Axios.get(API.GetSelfNotification + "/" + user_id)
		 .then(res=>{
		 	this.setState({notification_list : res.data});
		 })
		 .catch(err=>{
		 	
		 })
	}

	render(){
		const {notification_list} = this.state;
		const getNotificationId = (notification) => {
			const id = Number(notification.notification_id ?? notification.id);
			return Number.isSafeInteger(id) && id > 0 ? id : null;
		};
		return(
				<>
					<h2 className="text-center m-3 text-danger">All Previous Sending Notification</h2>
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
				</>
			);
	}
}
export default MyNotification;