import React, {Component} from 'react';
import cogoToast from '../utils/cogoToast';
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
		const notification_item = notification_list.map((notification)=>{
			return (
					<div className="row m-2 animated zoomIn" key={notification.notification_id}>
						<div class="col-md-6 offset-md-3">
							<Link to={`/notification/${notification.notification_id}`} className="notification-list-link">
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
					<h2 className="text-center m-3 text-danger">All Previous Sending Notification</h2>
					{notification_item}
				</>
			);
	}
}
export default MyNotification;