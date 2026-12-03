import React, {Component, Fragment} from 'react';
import {Button, Card, Col, Container, Modal, Row} from "react-bootstrap";
import cogoToast from '../../utils/cogoToast';
import API from './../api/api';
import {Navigate} from 'react-router-dom';
import {Link} from "react-router-dom";
import Axios from 'axios';
import SideBar from '../components/SideBar';
import confirmAction from '../../utils/confirmAction';
import ResponsiveDataTable from '../../components/ResponsiveDataTable';
import RichTextEditor from '../../components/RichTextEditor';
import {getFieldErrors, getFormError} from '../../utils/formValidation';
import {getCurrentMonthDateRange} from '../../utils/dateRange';

function hasRichTextContent(value) {
	return value.replace(/<[^>]*>/g, '').replace(/&nbsp;|&#160;/gi, ' ').trim().length > 0;
}

class SendNotification extends React.Component{
	state = {
		showReceiver : 'd-none',
		activeTab : 'database',
		customChecked : false,
		allChecked : true,
		redirectStatus : false,
		name : '',
		author_id : '',
		author_name  : '',
		msg_title : '',
		msg_body : '',
		email_body : '',
		sender_mobile : '',
		sender_email : '',
		receivers : '',
		data : [],
		...getCurrentMonthDateRange(),
		filterError : '',
		showSendModal : false,
		show : false,
		editID : '',
		errors : {},
		formError : '',
	}

	componentDidMount()
	{
		 let user = localStorage.getItem('login');
		 let id = localStorage.getItem('id');
		 let email = localStorage.getItem('email');
		 let phone = localStorage.getItem('phone');
        if(user==null)
        {
            this.setState({redirectStatus: true});
        }
        else{
        	this.setState({author_id: id, sender_email:email, sender_mobile:phone});
        }

        if (id) this.filterByDate();
	}

	filterByDate=()=>{
		const id = localStorage.getItem('id');
		const {from_date, to_date} = this.state;
		if (!from_date || !to_date) {
			this.setState({filterError: 'Choose both dates to filter message history.'});
			return;
		}
		if (from_date > to_date) {
			this.setState({filterError: 'The start date must be on or before the end date.'});
			return;
		}
		this.setState({filterError: ''});
		Axios.get(API.GetAllNotificationForAdmin + id, {params: {from_date, to_date}})
			.then((response) => this.setState({data: response.data}))
			.catch((error) => this.setState({filterError: getFormError(error, 'Unable to load message history.')}));
	}

	handleDateFilterChange=(field, value)=>{
		this.setState({[field]: value}, this.filterByDate);
	}

	resetDateFilter=()=>{
		this.setState({...getCurrentMonthDateRange(), filterError: ''}, this.filterByDate);
	}

	SendMessage=(e)=>{
		e.preventDefault();
		const {author_id, author_name, msg_title, msg_body} = this.state;

		const errors = {};
		if (!author_name.trim()) errors.author_name = 'Enter your name.';
		if (!msg_title.trim()) errors.msg_title = 'Enter a message title.';
		if (!hasRichTextContent(msg_body)) errors.msg_body = 'Enter your message.';
		this.setState({errors, formError: ''});
		if (Object.keys(errors).length) return;

			this.setState({submitBtn : 'Submitting...', isDisabled : true});
			let MyForm = new FormData();
			MyForm.append('author_id', author_id);
			MyForm.append('author_role', 'admin');
			MyForm.append('author_name', author_name);
			MyForm.append('msg_title', msg_title);
			MyForm.append('msg_body', msg_body);
			Axios.post(API.SendMessage, MyForm)
	                 .then(response=>{
	                   if(response.status===200)
	                   {
	                   		cogoToast.success('Message has been sent.');
							   this.setState({
								submitBtn : 'Submit', 
								isDisabled : false, 
							});
							this.clearForm();
							   this.filterByDate();
	                   }
	                   else
	                   {
							this.setState({
								submitBtn : 'Submit', 
								isDisabled : false,
								formError: 'The notification could not be sent. Please try again.',
							});
	                   }
	                 })
	                 .catch(error=>{
						const fieldErrors = getFieldErrors(error);
						this.setState({
							submitBtn: 'Submit',
							isDisabled: false,
							errors: fieldErrors,
							formError: Object.keys(fieldErrors).length ? '' : getFormError(error),
						});
	                 })
	}

	sendEmail=(e)=>{
		e.preventDefault();

		const {receivers, msg_title, email_body, customChecked} = this.state;
		const errors = {};
		if (!msg_title.trim()) errors.msg_title = 'Enter a message title.';
		if (!email_body.trim()) errors.email_body = 'Enter your message.';
		if (customChecked && !receivers.trim()) errors.receivers = 'Enter at least one recipient email.';
		else if (customChecked && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(receivers)) errors.receivers = 'Enter a valid email address.';
		this.setState({errors, formError: ''});
		if (Object.keys(errors).length) return;

			let myForm = new FormData();
		 	myForm.append('msg_title', msg_title);
			myForm.append('msg_body', email_body);
		 	myForm.append('receivers', 'ForAllUser');

			 // if(receivers.length==0)
			 // {
			 // 	myForm.append('receivers', 'ForAllUser');
			 // }

			 // else{
			 // 		myForm.append('receivers', receivers);
			 // }

			 Axios.post(API.SendEmailNotification, myForm)
			 	.then(res=>{
			 		if(res.status === 200 && res.data === 1)
			 		{
			 			cogoToast.success('Message has been sent...');
			 			this.clearForm();
						this.filterByDate();
			 		}
			 		else {
						this.setState({formError: 'The notification could not be sent. Please try again.'});
			 		}
			 	})
			 	.catch(err=>{
					const fieldErrors = getFieldErrors(err);
					this.setState({
						errors: fieldErrors,
						formError: Object.keys(fieldErrors).length ? '' : getFormError(err),
					});
			 	})



	}

	onshowReceivers=(action)=>
	{
		if(action==='custom')
	    {
	    	 this.setState({showReceiver : '', customChecked : true, allChecked : false});
	    }
	    else
	    {
	    	this.setState({showReceiver : 'd-none', customChecked : false, allChecked : true});
	    }
	}
    RedirectToLogin=()=>{
    if(this.state.redirectStatus===true)
    {
        return(
            <Navigate to="/admin/login" />
        )
    }
}

handleClose=()=>{
	this.setState({show:false});
	this.clearForm();
}

clearForm=()=>{
	this.setState({
		author_name : '',
		msg_title : '',
		msg_body : '',
		email_body: '',
		receivers : '',
		submitBtn: 'Submit',
		isDisabled: false,
		errors: {},
		formError: '',
	});
}

openSendModal=()=>{
	this.clearForm();
	this.setState({showSendModal: true, activeTab: 'database'});
}

closeSendModal=()=>{
	this.setState({showSendModal: false});
	this.clearForm();
}

editIconOnClick=(id)=>{
	this.setState({editID : id, errors: {}, formError: ''});
	Axios.get(API.GetNotification + id)
	.then(res=>{
		const notification = res.data?.[0];
		if (!notification) {
			cogoToast.error('Notification could not be loaded.');
			return;
		}
		this.setState({
			author_name : notification.author_name,
			msg_title : notification.msg_title,
			msg_body : notification.msg_body,
			show: true,
		});
	}).
	catch(error=>{
		cogoToast.error(getFormError(error, 'Notification could not be loaded.'));
	});
}

deleteIconOnClick=(id)=>{
	Axios.get(API.DeleteNotification + id)
	.then(res=>{
		if(res.status == 200 && res.data == 1)
			{
				cogoToast.success('Notification has been deleted!');
				this.componentDidMount();
			}
			else{
				cogoToast.error('Something went wrong!');
			}
	})
	.catch(err=>{
		cogoToast.error('Something went wrong!');
	});
}

EditNotification=()=>{
	const{editID, author_name, msg_title, msg_body} = this.state;
	const errors = {};
	if (!author_name.trim()) errors.author_name = 'Enter the author name.';
	if (!msg_title.trim()) errors.msg_title = 'Enter a message title.';
	if (!hasRichTextContent(msg_body)) errors.msg_body = 'Enter your message.';
	this.setState({errors, formError: ''});
	if (Object.keys(errors).length) return;

			let myForm = new FormData();
			myForm.append('notify_id', editID);
			myForm.append('author_name', author_name);
			myForm.append('msg_title', msg_title);
			myForm.append('msg_body', msg_body);
		Axios.post(API.EditNotification, myForm)
		.then(res=>{
			if(res.status == 200 && res.data == 1)
			{
				cogoToast.success('Notification has been updated');
				this.clearForm();
				this.handleClose();
				this.componentDidMount();
			}
			else{
				this.setState({formError: 'The notification could not be updated. Please try again.'});
			}
		})
		.catch(err=>{
			const fieldErrors = getFieldErrors(err);
			this.setState({
				errors: fieldErrors,
				formError: Object.keys(fieldErrors).length ? '' : getFormError(err),
			});
		})
}

 render(){
		const {data, show, showSendModal, showReceiver, customChecked, allChecked, author_name, msg_title, msg_body, sender_email, sender_mobile, receivers, from_date, to_date, filterError} = this.state;
 	const columns = [
            {
                name: 'Author',
                selector: 'author_name',
                sortable: true,

            },
            {
                name: 'Title',
                selector: row => row.msg_title,
                sortable: true,
                cell: row => (
					<Link
						to={`/admin/notification/${row.id}`}
						state={{backTo: '/admin/send_notification'}}
						className="notification-table-title"
					>
						{row.msg_title}
					</Link>
				),
            },
            {
                name: 'Date',
                selector: 'create_date',
                sortable: true,
            }, 
            {
                name: 'Action',
                selector: 'id',
                sortable: false,
                width: '104px',
                minWidth: '104px',
                cell: row => (
                    <div className="table-action-group">
                        <button type="button" onClick={this.editIconOnClick.bind(this,row.id)} className="table-action-button table-action-success" title="Edit notification" aria-label="Edit notification">
                            <i className="fa fa-edit"/>
                        </button>
                        <button type="button" onClick={async()=>{
                            if(await confirmAction({title: 'Delete this message?', text: 'This action cannot be undone.', confirmButtonText: 'Delete message'})) {
                                this.deleteIconOnClick(row.id);
                            }
                        }} className="table-action-button table-action-danger" title="Delete notification" aria-label="Delete notification">
                            <i className="fa fa-trash-alt"/>
                        </button>
                    </div>
                )
            },
        ];
 	return(
 		<Fragment>
		<SideBar title="Messages">
			<div className="animated zoomIn">
				<div className="container-fluid p-3 p-md-4">
			<div className="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2">
				<h4 className="text-danger mb-0">Messages</h4>
				<Button variant="primary" size="sm" className="message-send-trigger align-self-end" onClick={this.openSendModal}>Send message</Button>
			</div>
			<hr/>
			<Modal centered scrollable animation={false} size="lg" show={showSendModal} onHide={this.closeSendModal}>
				<Modal.Header closeButton>
					<Modal.Title>Send message</Modal.Title>
				</Modal.Header>
				<Modal.Body>
			  <div className="notification-tabs" role="tablist" aria-label="Notification delivery method">
			    {[
					{key: 'database', label: 'In-app message'},
					{key: 'email', label: 'E-mail'},
					{key: 'sms', label: 'SMS'},
				].map(({key, label}) => (
					<button
						key={key}
						id={`notification-tab-${key}`}
						type="button"
						role="tab"
						aria-selected={this.state.activeTab === key}
						aria-controls={`notification-panel-${key}`}
						className={`notification-tab${this.state.activeTab === key ? ' active' : ''}`}
						onClick={() => this.setState({activeTab: key, errors: {}, formError: ''})}
					>
						{label}
					</button>
				))}
			  </div>

			{this.state.activeTab === 'database' && (
			<div id="notification-panel-database" className="notification-panel" role="tabpanel" aria-labelledby="notification-tab-database" tabIndex={0}>
				<br/>
			  <h5><center>Notification Send via Database</center></h5>
			 <hr/>
			   <form method="POST" onSubmit={this.SendMessage}>
			      <div className="form-group">
			        <label htmlFor="database-author">Your Name :</label>
			        <input type="text" className={`form-control ${this.state.errors.author_name ? 'is-invalid' : ''}`} aria-invalid={Boolean(this.state.errors.author_name)} value={author_name} onChange={(e)=>this.setState({author_name:e.target.value, errors: {...this.state.errors, author_name: ''}, formError: ''})} placeholder="Enter your name..." id="database-author"/>
					{this.state.errors.author_name && <p className="field-error" role="alert">{this.state.errors.author_name}</p>}
			      </div>
			      <div className="form-group">
			        <label htmlFor="database-title">Message Title :</label>
			        <input type="text" className={`form-control ${this.state.errors.msg_title ? 'is-invalid' : ''}`} aria-invalid={Boolean(this.state.errors.msg_title)} value={msg_title} onChange={(e)=>this.setState({msg_title:e.target.value, errors: {...this.state.errors, msg_title: ''}, formError: ''})} placeholder="Enter message title..." id="database-title"/>
					{this.state.errors.msg_title && <p className="field-error" role="alert">{this.state.errors.msg_title}</p>}
			      </div>
			      <div className="form-group">
			        <label htmlFor="database-body">Message Body :</label>
					<RichTextEditor id="database-body" value={msg_body} invalid={Boolean(this.state.errors.msg_body)} onChange={(value)=>this.setState({msg_body:value, errors: {...this.state.errors, msg_body: ''}, formError: ''})}/>
					{this.state.errors.msg_body && <p className="field-error" role="alert">{this.state.errors.msg_body}</p>}
			      </div>
				  {this.state.formError && <p className="field-error" role="alert">{this.state.formError}</p>}
			      <div className="notification-form-actions message-form-actions d-flex align-items-center gap-2 mt-3">
			        <button type="submit" className="btn btn-success" disabled={this.state.isDisabled}>Send</button>
				    <button type="button" onClick={this.clearForm} className="btn btn-outline-secondary">Clear</button>
			      </div>
			    </form>   


			</div>
			)}

			{this.state.activeTab === 'email' && (
			<div id="notification-panel-email" className="notification-panel" role="tabpanel" aria-labelledby="notification-tab-email" tabIndex={0}>
					<br/>
			   <h5><center>Notification Send via E-mail</center></h5>
			    <hr/>
			  <form method="POST" onSubmit={this.sendEmail}>
			      <div className="form-group">
			        <label htmlFor="email-sender">From :</label>
			        <input type="email" className="form-control" value={sender_email}  disabled placeholder="Sender email address..." id="email-sender"/>
			      </div>
			      {/*
			      	<div class="form-group">
			        <label for="name">To :</label>
			        <label>
			        	<input type="radio" className="ml-3" checked={customChecked} name="via" onClick={(e)=>this.onshowReceivers('custom')} id="custom" value=""/> Custom
			        </label>
			        <label>
			        	<input type="radio" className="ml-3" checked={allChecked} name="via" onClick={(e)=>this.onshowReceivers('all')} id="all" value=""/> All
			        </label>
			        <input type="text" className={showReceiver + " form-control"} value={receivers}  onChange={(e)=>this.setState({receivers:e.target.value})} placeholder="Enter receivers mail address..." id="name"/>
			      </div>
			      */}
			      <div className="form-group">
			        <label htmlFor="email-title">Message Title :</label>
			        <input type="text" className={`form-control ${this.state.errors.msg_title ? 'is-invalid' : ''}`} aria-invalid={Boolean(this.state.errors.msg_title)} value={msg_title} onChange={(e)=>this.setState({msg_title:e.target.value, errors: {...this.state.errors, msg_title: ''}, formError: ''})} placeholder="Enter message title..." id="email-title"/>
					{this.state.errors.msg_title && <p className="field-error" role="alert">{this.state.errors.msg_title}</p>}
			      </div>
			      <div className="form-group">
			        <label htmlFor="email-body">Message Body :</label>
			        <textarea rows="5" className={`form-control ${this.state.errors.email_body ? 'is-invalid' : ''}`} aria-invalid={Boolean(this.state.errors.email_body)} value={this.state.email_body} onChange={(e)=>this.setState({email_body:e.target.value, errors: {...this.state.errors, email_body: ''}, formError: ''})} id="email-body">
			        </textarea>
					{this.state.errors.email_body && <p className="field-error" role="alert">{this.state.errors.email_body}</p>}
			      </div>
				  {this.state.formError && <p className="field-error" role="alert">{this.state.formError}</p>}
			      <div className="notification-form-actions message-form-actions d-flex align-items-center gap-2 mt-3">
			        <button type="submit" className="btn btn-success" disabled={this.state.isDisabled}>Send</button>
			        <button type="button" onClick={this.clearForm} className="btn btn-outline-secondary">Clear</button>
			      </div>
			    </form> 
			</div>
			)}
		{this.state.activeTab === 'sms' && (
		<div id="notification-panel-sms" className="notification-panel" role="tabpanel" aria-labelledby="notification-tab-sms" tabIndex={0}>
					<br/>
			   <h5><center>Notification Send via SMS</center></h5>
			    <hr/>
			  <div className="notification-unavailable" role="status">
				  SMS delivery is not configured yet. Configure an SMS provider before sending text messages.
			  </div>
			</div>
			)}
					</Modal.Body>
					<Modal.Footer>
						<Button variant="outline-secondary" onClick={this.closeSendModal}>Close</Button>
					</Modal.Footer>
				</Modal>
		<div>
			<div className="m-4">
				<h4 className="text-danger"><center>Message history</center></h4><hr/>
				  <div className="report-date-filters">
					<label>From <input value={from_date} onChange={(event)=>this.handleDateFilterChange('from_date', event.target.value)} className="form-control form-control-sm" type="date"/></label>
					<label>To <input value={to_date} onChange={(event)=>this.handleDateFilterChange('to_date', event.target.value)} className="form-control form-control-sm" type="date"/></label>
					<button type="button" onClick={this.resetDateFilter} className="btn btn-sm btn-outline-secondary">Reset dates</button>
					{filterError && <p className="field-error w-100" role="alert">{filterError}</p>}
				  </div>
				  <ResponsiveDataTable
	                noHeader={true}
	                paginationPerPage={5}
	                pagination={true}
	                columns={columns}
	                data={data} />
			</div>
			</div>
			</div>
			</div>
 		</SideBar>
        <Modal centered scrollable={true} animation={false} className="animated zoomIn" show={show} onHide={this.handleClose}>
                    <Modal.Header>
                        <strong><p className="text-danger">Edit Notification</p></strong>
                    </Modal.Header>
                    <Modal.Body>
                        <label className="form-label"><b>Author Name</b></label>
                        <input value={author_name} aria-invalid={Boolean(this.state.errors.author_name)} onChange={(e)=>this.setState({author_name:e.target.value, errors: {...this.state.errors, author_name: ''}, formError: ''})} className={`form-control form-control-sm ${this.state.errors.author_name ? 'is-invalid' : ''}`} type="text"/>
						{this.state.errors.author_name && <p className="field-error" role="alert">{this.state.errors.author_name}</p>}
                        <label className="form-label"><b>Message Title</b></label>
                        <textarea value={msg_title} aria-invalid={Boolean(this.state.errors.msg_title)} onChange={(e)=>this.setState({msg_title:e.target.value, errors: {...this.state.errors, msg_title: ''}, formError: ''})} className={`form-control form-control-sm ${this.state.errors.msg_title ? 'is-invalid' : ''}`} type="text"/>
						{this.state.errors.msg_title && <p className="field-error" role="alert">{this.state.errors.msg_title}</p>}
                         <label className="form-label"><b>Message Body</b></label>
                        <RichTextEditor id="notification-edit-body" value={msg_body} invalid={Boolean(this.state.errors.msg_body)} onChange={(value)=>this.setState({msg_body:value, errors: {...this.state.errors, msg_body: ''}, formError: ''})}/>
						{this.state.errors.msg_body && <p className="field-error" role="alert">{this.state.errors.msg_body}</p>}
						{this.state.formError && <p className="field-error" role="alert">{this.state.formError}</p>}
                        
                    </Modal.Body>
                    <Modal.Footer>
                        <Button className="btn-sm btn-danger" onClick={this.handleClose}>
                            Close
                        </Button>
                        <button  className="btn btn-sm btn-success"  onClick={this.EditNotification}>
                            Update
                        </button>
                    </Modal.Footer>
            </Modal>
 		 {this.RedirectToLogin()}
 		</Fragment>
 		)
 	
 }
}
export default SendNotification;