import React, {Component, Fragment} from 'react';
import {Button, Card, Col, Container, Modal, Row} from "react-bootstrap";
import ResponsiveDataTable from '../../components/ResponsiveDataTable';
import Axios from 'axios';
import API from './../api/api';
import cogoToast from '../../utils/cogoToast';
import {Navigate} from 'react-router-dom';
import SideBar from '../components/SideBar';
import MemberTokenSelect from '../../components/MemberTokenSelect';
import Select2Field from '../../components/Select2Field';
import confirmAction from '../../utils/confirmAction';
import {getFieldErrors, getFormError} from '../../utils/formValidation';
import {getCurrentMonthDateRange} from '../../utils/dateRange';

const PAYMENT_MONTHS = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
];

const PAYMENT_STATUSES = [
    {value: 'Complete', label: 'Complete'},
    {value: 'Processing', label: 'Processing'},
    {value: 'Pending', label: 'Pending'},
    {value: 'Failed', label: 'Failed'},
    {value: 'Canceled', label: 'Canceled'},
    {value: 'Completed', label: 'Completed (legacy)'},
];

function getPaymentPeriod(year, month) {
    const monthIndex = PAYMENT_MONTHS.indexOf(month);
    if (monthIndex < 0 || !year) return '';
    return `${String(year).padStart(4, '0')}-${String(monthIndex + 1).padStart(2, '0')}`;
}

class Payment extends React.Component{
        state={
            dataTable : [],
            allDataTable: [],
            members: [],
            memberLoadError: '',
            token_no   : '',
            ...getCurrentMonthDateRange(),
            show : false,
            editID : '',
            token_no : '',
            payment_period : '',
            payment_status : '',
            amount : '',
            redirectStatus : false,
            modalTitle : 'Make New Payment',
            btnText : 'Save',
            redirectStatus : false,
            errors : {},
            formError : '',
            filterError : '',
        }

        componentDidMount=()=>{
            let user = localStorage.getItem('login');
            if(user==null)
            {
                this.setState({redirectStatus: true});
            }
            this.loadMembers();
             this.filterByDate();
     }

       loadMembers=()=>{
            Axios.get(API.AllMembers)
               .then(({data})=>{
                   if (!Array.isArray(data)) {
                       this.setState({members: [], memberLoadError: 'Unable to load canteen members.'});
                       return;
                   }
                   const members = data.filter(member => member.role === 'user');
                   this.setState({
                       members,
                       memberLoadError: members.length ? '' : 'No members are available in this canteen.',
                   });
               })
               .catch(error=>{
                   this.setState({
                       members: [],
                       memberLoadError: getFormError(error, 'Unable to load canteen members.'),
                   });
               });
        }

       resetForm=()=>{
            this.setState({...getCurrentMonthDateRange(), filterError: ''}, this.filterByDate);
        }

        clearForm=()=>{
                this.setState({token_no : '', editID : '', payment_period : '', payment_status : '', amount : '', errors: {}, formError: ''});
            this.componentDidMount();
        }
     
      filterByDate=()=>{
       const {from_date, to_date} = this.state;

       if (!from_date || !to_date) {
           this.setState({filterError: 'Choose both dates to filter payments.'});
           return;
       }
       if (from_date > to_date) {
           this.setState({filterError: 'The start date must be on or before the end date.'});
           return;
       }
       this.setState({filterError: ''});
       let myData = new FormData();
       myData.append('from_date', from_date);
       myData.append('to_date', to_date);

       Axios.post(API.GetAllPaymentByDate, myData)
         .then(response=>{
             this.setState({dataTable : response.data});
         })
         .catch(error=>{
            this.setState({filterError: getFormError(error)});
         });
     } 

     handleFilterDateChange=(field, value)=>{
         this.setState({[field]: value, filterError: ''}, this.filterByDate);
     }

    handleClose=()=>{
        this.setState({show:false});
        this.clearForm();
    }

    handleOpen=()=>{
        this.clearForm();
        this.setState({
            show:true,
            modalTitle: 'Make New Payment',
            btnText: 'Save',
        });
    }

    deleteIconOnClick=(id)=>{
                 Axios.delete(API.DeletePayment + id)
                 .then(response=>{
                    if(response.status == 200 && response.data == 1)
                    {
                             this.componentDidMount();
                             cogoToast.success('Payment has been deleted');
                    }
                    else{
                         cogoToast.error('Something went wrong!');
                    }
                     
                 })
                 .catch(error=>{
                     cogoToast.error('Something went wrong!');
                 })
    }

    editIconOnClick=(id)=>{
       this.handleOpen();
       this.setState({editID:id, modalTitle : 'Edit Payment', btnText : 'Update'})
       Axios.get(API.GetPaymentById + id)
                 .then(response=>{
                         this.setState({
                            token_no: response.data.token_no,
                            payment_period: getPaymentPeriod(response.data.year, response.data.month),
                            payment_status: response.data.status,
                            amount: response.data.amount,
                        })
                 })
                 .catch(error=>{
                    
                 })

    }

    onSubmitHandler=()=>{
        const {token_no, editID, payment_period, payment_status, amount} = this.state;
        const errors = {};
        if (!token_no.trim()) errors.token_no = 'Enter a token number.';
        if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(payment_period)) errors.payment_period = 'Choose a valid payment month.';
        if (!payment_status) errors.payment_status = 'Choose a payment status.';
        if (!amount || !Number.isFinite(Number(amount)) || Number(amount) <= 0) errors.amount = 'Enter an amount greater than zero.';
        this.setState({errors, formError: ''});
        if (Object.keys(errors).length) return;

        const [selected_year, monthNumber] = payment_period.split('-');
        const selected_month = PAYMENT_MONTHS[Number(monthNumber) - 1];
        this.setState({btnText: editID ? 'Updating...' : 'Saving...'});
        let formData = new FormData;
        formData.append("token_no", token_no);
        formData.append("year", selected_year);
        formData.append("month", selected_month);
        formData.append("status", payment_status);
        formData.append("amount", amount);

        if(editID == "")
        {
            Axios.post(API.AddPayment, formData)
            .then(response=>{
                if(response.status == 200 && response.data == 1)
                {
                    this.clearForm();
                    this.handleClose();
                    cogoToast.success('New Payment Saved Successfully');
                }

                else{
                    this.setState({btnText: 'Save', formError: 'The payment could not be saved.'});
                }
            })
            .catch(error=>{
                const fieldErrors = getFieldErrors(error, {year: 'payment_period', month: 'payment_period', status: 'payment_status'});
                this.setState({
                    btnText: 'Save',
                    errors: fieldErrors,
                    formError: Object.keys(fieldErrors).length ? '' : getFormError(error),
                });
            })
        }

        else {
             formData.append("payment_id", editID);
             Axios.post(API.EditPayment, formData)
                .then(response=>{
                    if(response.status == 200 && response.data == 1)
                    {
                        this.clearForm();
                        this.handleClose();
                        cogoToast.success('Payment Updated Successfully');
                    }

                    else{
                        this.setState({btnText: 'Update', formError: 'The payment could not be updated.'});
                    }
                })
                .catch(error=>{
                    const fieldErrors = getFieldErrors(error, {year: 'payment_period', month: 'payment_period', status: 'payment_status'});
                    this.setState({
                        btnText: 'Update',
                        errors: fieldErrors,
                        formError: Object.keys(fieldErrors).length ? '' : getFormError(error),
                    });
                });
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

 render(){
    const {from_date, to_date, show, token_no , btnText, amount, payment_period, payment_status} = this.state;

     const payments = [
            {
                name: 'Payment Date',
                selector: 'payment_date',
                sortable: true,

            },  
            {
                name: 'Payment Time',
                selector: 'payment_time',
                sortable: true,

            }, 
            {
                name: 'Token No',
                selector: 'token_no',
                sortable: false,
            },
            {
                name: 'Name',
                selector: 'name',
                sortable: true,

            },
            {
                name: 'Phone',
                selector: 'phone',
                sortable: true,

            },
            {
                name: 'Amount',
                selector: 'amount',
                sortable: true,
            },
            {
                name: 'TrxID',
                selector: 'transaction_id',
                sortable: true,
            }, 
            {
                name: 'Status',
                selector: 'status',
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
                        <button type="button" onClick={this.editIconOnClick.bind(this,row.id)} className="table-action-button table-action-success" title="Edit payment" aria-label="Edit payment">
                            <i className="fa fa-edit"/>
                        </button>
                        <button type="button" onClick={async()=>{
                            if(await confirmAction({title: 'Delete this payment?', text: 'This action cannot be undone.', confirmButtonText: 'Delete payment'})) {
                                this.deleteIconOnClick(row.id);
                            }
                        }} className="table-action-button table-action-danger" title="Delete payment" aria-label="Delete payment">
                            <i className="fa fa-trash-alt"/>
                        </button>
                    </div>
                )
            },
        ];

 	return(
 		<Fragment>
            <SideBar title="Make Payment">
 			  <div className="container-fluid animated zoomIn transaction-preview">
                   <button onClick={this.handleOpen} className="btn btn-info mb-3">Add New Payment</button>
                    <h3 className="heading-title text-danger text-center m-3">All Payment Details</h3><hr/>
                    <div className="report-date-filters">
                        <label>From <input value={from_date} onChange={(e)=> this.handleFilterDateChange('from_date', e.target.value)} className="form-control form-control-sm" type="date"/></label>
                        <label>To <input value={to_date} onChange={(e)=> this.handleFilterDateChange('to_date', e.target.value)} className="form-control form-control-sm" type="date"/></label>
                        <button onClick={this.resetForm} className="btn btn-sm btn-outline-secondary">Reset dates</button>
                        {this.state.filterError && <p className="field-error w-100" role="alert">{this.state.filterError}</p>}
                    </div>
                </div>
                <hr/>
                    <ResponsiveDataTable
                        noHeader={true}
                        paginationPerPage={5}
                        pagination={true}
                        columns={payments}
                        data={this.state.dataTable}
                    />
                <br/>
                <br/>
                <br/>
            </SideBar>
            <Modal id="payment-form-modal" centered scrollable={true} animation={false} className="animated zoomIn" show={show} onHide={this.handleClose}>
                    <Modal.Header>
                        <strong><p className="text-danger">{this.state.modalTitle}</p></strong>
                    </Modal.Header>
                    <Modal.Body>
                        <label className="form-label" htmlFor="admin-payment-member"><b>Member</b></label>
                        <MemberTokenSelect
                            id="admin-payment-member"
                            value={String(token_no || '')}
                            members={this.state.members}
                            onChange={(value)=> this.setState({
                                token_no: value,
                                errors: {...this.state.errors, token_no: ''},
                                formError: '',
                            })}
                            dropdownParent="#payment-form-modal .modal-content"
                            ariaLabel="Search member by name or token"
                        />
                        {this.state.errors.token_no && <p className="field-error" role="alert">{this.state.errors.token_no}</p>}
                        {this.state.memberLoadError && <p className="field-error" role="alert">{this.state.memberLoadError}</p>}
                        <label className="form-label" htmlFor="payment-period"><b>Payment Month</b></label>
                            <input
                                id="payment-period"
                                type="month"
                                value={payment_period}
                                onChange={(event)=> this.setState({
                                    payment_period: event.target.value,
                                    errors: {...this.state.errors, payment_period: ''},
                                    formError: '',
                                })}
                                aria-label="Payment month and year"
                                aria-invalid={Boolean(this.state.errors.payment_period)}
                                className={`form-control form-control-sm ${this.state.errors.payment_period ? 'is-invalid' : ''}`}
                            />
                            {this.state.errors.payment_period && <p className="field-error" role="alert">{this.state.errors.payment_period}</p>}
                            <label className="form-label"><b>Payment Status</b></label> <Select2Field dropdownParent="#payment-form-modal .modal-content" value={payment_status} onChange={(value)=> this.setState({payment_status : value, errors: {...this.state.errors, payment_status: ''}, formError: ''})} ariaLabel="Payment status">
                                <option value="" disabled>Choose Payment Status</option>
                                {PAYMENT_STATUSES.map(({value, label}) => (
                                    <option key={value} value={value}>{label}</option>
                                ))}
                            </Select2Field>
                            {this.state.errors.payment_status && <p className="field-error" role="alert">{this.state.errors.payment_status}</p>}
                             <label className="form-label"><b>Pay Amount</b></label>
                        <input value={amount} aria-invalid={Boolean(this.state.errors.amount)} onChange={(e)=> {this.setState({amount:e.target.value, errors: {...this.state.errors, amount: ''}, formError: ''})}} className={`form-control form-control-sm ${this.state.errors.amount ? 'is-invalid' : ''}`} type="number" min="0" step="0.01"/>
                        {this.state.errors.amount && <p className="field-error" role="alert">{this.state.errors.amount}</p>}
                        {this.state.formError && <p className="field-error" role="alert">{this.state.formError}</p>}
                    </Modal.Body>
                    <Modal.Footer>
                        <Button className="btn-sm btn-danger" onClick={this.handleClose}>
                            Close
                        </Button>
                        <button  className="btn btn-sm btn-success"  onClick={this.onSubmitHandler}>
                            {btnText}
                        </button>
                    </Modal.Footer>
                </Modal>
          {this.RedirectToLogin()}
 		</Fragment>
 		)
 }
}
export default Payment;