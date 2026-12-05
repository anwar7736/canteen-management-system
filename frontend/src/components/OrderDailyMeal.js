import React, {Component, Fragment} from 'react';
import {Button, Card, Col, Container, Modal, Row} from "react-bootstrap";
import ResponsiveDataTable from './ResponsiveDataTable';
import MealQuantityStepper from './MealQuantityStepper';
import Axios from 'axios';
import API from '../api/API';
import confirmAction from '../utils/confirmAction';
import {Navigate} from 'react-router-dom';
import cogoToast from '../utils/cogoToast';
import {getFieldErrors, getFormError} from '../utils/formValidation';
import {getCurrentMonthDateRange} from '../utils/dateRange';

function getNextMealDate() {
    const date = new Date();
    date.setDate(date.getDate() + 1);
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

class UserList extends React.Component{
        state={
            dataTable : [],
            meal_given_date: getNextMealDate(),
            ...getCurrentMonthDateRange(),
            filterError: '',
            lunch : '1',
            dinner : '1',
            notes : '',
            show:false,
            deleteID:"",
            editID:"",
            loadingOrder: false,
            lunchEditable: false,
            dinnerEditable: false,
            detailsEditable: false,
            undoOrderId: "",
            user_id : "",
            token_no : "",
            delivery_charge: '0',
            existingOrderIsParcel: false,
            defaultDeliveryCharge: null,
            deliveryConfigError: '',
            modalTitle : 'Order Meal',
            btnText : 'Save Order',
            undoBtn : 'd-none',
            yes : false,
            no  : true,
            errors : {},
            formError : '',
            saving : false,

        }
    componentDidMount(){
         const user_id = localStorage.getItem('id');
         const token_no = localStorage.getItem('token_no');
         const name = localStorage.getItem('name');
         window.addEventListener('tenant-data-changed', this.handleTenantDataChanged);
         this.setState({user_id : user_id, token_no : token_no, name: name}, () => {
             this.loadOrdersByDateRange();
         });
         this.loadDeliveryConfig();
     }

    componentWillUnmount(){
        window.removeEventListener('tenant-data-changed', this.handleTenantDataChanged);
        clearTimeout(this.undoTimer);
    }

    handleTenantDataChanged=()=>{
        const {user_id, token_no} = this.state;
        if (!user_id || !token_no) return;
        this.loadOrdersByDateRange();
    }

    loadDeliveryConfig=()=>{
        Axios.get(API.GetDeliveryConfig)
            .then(({data})=>{
                const charge = Number(data.default_charge);
                if (!Number.isInteger(charge) || charge < 0) {
                    this.setState({deliveryConfigError: 'The delivery charge is not configured correctly.'});
                    return;
                }
                this.setState({defaultDeliveryCharge: charge, deliveryConfigError: ''});
            })
            .catch(error=>{
                this.setState({
                    deliveryConfigError: getFormError(error, 'Unable to load the delivery charge.'),
                });
            });
    }

    loadOrdersByDateRange=()=>{
         const {user_id, token_no, from_date, to_date} = this.state;
         if (!user_id || !token_no || !from_date || !to_date) return;
         if (from_date > to_date) {
             this.setState({filterError: 'The start date must be on or before the end date.'});
             return;
         }

         this.setState({filterError: ''});
         Axios.get(API.GetTodayOrderInfo + "/" + user_id + "/" + token_no, {
             params: {from_date, to_date, include_cancelled: 1},
         })
             .then(response=>{
                 if (this.state.from_date === from_date && this.state.to_date === to_date) {
                     this.setState({dataTable: response.data});
                 }
             })
             .catch(error=>{
                 if (this.state.from_date === from_date && this.state.to_date === to_date) {
                     this.setState({filterError: getFormError(error, 'Unable to load meal orders.')});
                 }
             });
     }

    handleOrderDateFilterChange=(field, value)=>{
        this.setState({[field]: value}, this.loadOrdersByDateRange);
    }

    resetOrderDateFilter=()=>{
        this.setState({...getCurrentMonthDateRange(), filterError: ''}, this.loadOrdersByDateRange);
    }

    onMealDateChange=(event)=>{
        const meal_given_date = event.target.value;
        this.setState({
            meal_given_date,
            errors: {...this.state.errors, meal_given_date: ''},
            formError: '',
        });
    }

    onSubmitHandler=()=>
    {
        const {lunch, dinner, notes, editID, yes, user_id, token_no, meal_given_date} = this.state;
        const errors = {};
        const lunchQuantity = Number(lunch);
        const dinnerQuantity = Number(dinner);
        if (yes && this.state.defaultDeliveryCharge === null && !(editID && this.state.existingOrderIsParcel)) {
            this.setState({formError: this.state.deliveryConfigError || 'Unable to confirm the delivery charge.'});
            return;
        }
        if (!meal_given_date) errors.meal_given_date = 'Choose a meal date.';
        else if (meal_given_date < getNextMealDate()) errors.meal_given_date = 'Choose tomorrow or a later date.';
        if (lunchQuantity === 0 && dinnerQuantity === 0) errors.meal = 'Choose at least one meal quantity.';
        if (!Number.isInteger(lunchQuantity) || lunchQuantity < 0 || lunchQuantity > 5) errors.lunch = 'Enter a whole number from 0 to 5.';
        if (!Number.isInteger(dinnerQuantity) || dinnerQuantity < 0 || dinnerQuantity > 5) errors.dinner = 'Enter a whole number from 0 to 5.';
        this.setState({errors, formError: ''});
        if (Object.keys(errors).length) return;
        this.setState({saving: true});

        if(editID == ''){
            let myOrder = new FormData();
            myOrder.append('token_no', token_no);
            myOrder.append('lunch', Number(lunch));
            myOrder.append('dinner', Number(dinner));
            myOrder.append('parcel', Number(yes));
            myOrder.append('notes', notes);
            myOrder.append('meal_given_date', meal_given_date);
            Axios.post(API.OrderDailyMeal, myOrder)
            .then(response=>{
                    if(response.status==200 && response.data==1)
                    {
                         this.resetForm();
                         this.handleClose();
                         cogoToast.success('Order placed successfully');
                         this.loadOrdersByDateRange();

                    }
                    else{
                         this.setState({saving: false, formError: String(response.data)});
                    }
                 })
                 .catch(error=>{
                    const fieldErrors = getFieldErrors(error);
                    const formError = Object.keys(fieldErrors).length ? '' : getFormError(error);
                    const isDuplicateOrder = error?.response?.status === 409;
                    if (isDuplicateOrder) cogoToast.error(formError);
                    this.setState({
                        errors: fieldErrors,
                        saving: false,
                        formError: isDuplicateOrder ? '' : formError,
                    });
                 })
        }
        else
        {
            let editOrder = new FormData();
            editOrder.append("order_id", editID);
            editOrder.append("token_no", token_no);
            editOrder.append("lunch", Number(lunch));
            editOrder.append("dinner", Number(dinner));
            editOrder.append('parcel', Number(yes));
            editOrder.append('notes', notes);
             Axios.post(API.ChangeOrderedMeal, editOrder)
                 .then(response=>{
                    if(response.status==200 && response.data==1)
                    {
                         this.handleClose();
                         cogoToast.success('Meal order updated successfully');
                         this.loadOrdersByDateRange();

                    }
                    else{
                        this.setState({saving: false});
                        this.handleClose();
                         cogoToast.info('Nothing to Changes');
                    }
                 })
                 .catch(error=>{

                    const fieldErrors = getFieldErrors(error);
                    const formError = Object.keys(fieldErrors).length ? '' : getFormError(error);
                    const isDuplicateOrder = error?.response?.status === 409;
                    if (isDuplicateOrder) cogoToast.error(formError);
                    this.setState({
                        errors: fieldErrors,
                        saving: false,
                        formError: isDuplicateOrder ? '' : formError,
                    });
                 })
        
     }
    }
    resetForm=()=>{
        this.setState({
            lunch: '1',
            dinner: '1',
            yes: false,
            no: true,
            notes: '',
            delivery_charge: '0',
            existingOrderIsParcel: false,
            btnText: 'Save Order',
            modalTitle: 'Order Meal',
            editID: '',
            deleteID: '',
            loadingOrder: false,
            lunchEditable: false,
            dinnerEditable: false,
            detailsEditable: false,
            errors: {},
            formError: '',
            saving: false,
        });
    }

    handleClose=()=>{
        this.setState({show:false});
        this.resetForm();
    }

    handleOpen=()=>{
        this.resetForm();
        this.setState({ show:true});
    }

    cancelOrderOnClick=(id)=>{
        Axios.get(API.DeleteTodayOrder + id)
            .then(()=>{
                clearTimeout(this.undoTimer);
                this.setState({undoOrderId: id, undoBtn: ''});
                this.loadOrdersByDateRange();
                cogoToast.success('Meal order cancelled');
                this.undoTimer = setTimeout(()=>{
                    this.setState({undoBtn: 'd-none', undoOrderId: ''});
                }, 4000);
            })
            .catch(error=>{
                this.loadOrdersByDateRange();
                cogoToast.error(getFormError(error, 'Unable to cancel this meal order.'));
            });
    }


    restoreOrder=()=>{
        const {undoOrderId} = this.state;
        if (!undoOrderId) return;
        Axios.get(API.RestoreTodayOrder + undoOrderId)
            .then(()=>{
                clearTimeout(this.undoTimer);
                this.setState({undoBtn: 'd-none', undoOrderId: ''});
                this.loadOrdersByDateRange();
                cogoToast.success('Order restored successfully');
            })
            .catch(error=>{
                this.loadOrdersByDateRange();
                cogoToast.error(getFormError(error, 'Unable to restore this meal order.'));
            });
    }

    parcelStatus=(status)=>{
        if(status === 'Yes')
        {
            this.setState({yes : true, no : false});
        }
        else
        {
            this.setState({yes : false, no : true});
        }
    }

    editIconOnClick=(order)=>{
       this.handleOpen();
       this.setState({
           editID: order.id,
           meal_given_date: order.meal_given_date,
           modalTitle: 'Update Meal Order',
           btnText: 'Update Order',
           loadingOrder: true,
       });
       const{user_id, token_no} = this.state;
       Axios.get(API.GetTodayOrderInfo + "/" + user_id + "/" + token_no, {params: {date: order.meal_given_date}})
                 .then(response=>{
                         const order = response.data[0];
                         if (!order) {
                            this.handleClose();
                            cogoToast.error('The selected meal order could not be loaded.');
                            return;
                         }
                         if(order.is_parcel==="Yes")
                         {
                            this.setState({yes : true, no : false});
                         }
                         else {
                             this.setState({yes : false, no : true});
                         }
                         this.setState({
                            lunch: order.lunch,
                            dinner: order.dinner,
                            notes : order.notes || '',
                            delivery_charge: String(order.delivery_charge ?? 0),
                            existingOrderIsParcel: order.is_parcel === 'Yes',
                            meal_given_date: order.meal_given_date,
                            lunchEditable: Boolean(order.lunch_editable),
                            dinnerEditable: Boolean(order.dinner_editable),
                            detailsEditable: Boolean(order.details_editable),
                            loadingOrder: false,
                        })
                 })
                 .catch(error=>{
                    this.handleClose();
                    cogoToast.error(getFormError(error, 'The selected meal order could not be loaded.'));
                 })

    }
 render(){
    const {lunch, dinner, notes, yes, no, btnText, show, name, token_no, undoBtn, meal_given_date, editID, from_date, to_date, filterError} = this.state;

 	const columns = [
            {
                name: 'Meal Take Date',
                selector: 'meal_given_date',
                sortable: true,

            },
            {
                name: 'Token No',
                selector: 'token_no',
                sortable: true,
            },
            {
                name: 'Lunch',
                selector: 'lunch',
                sortable: true,
            },
            {
                name: 'Dinner',
                selector: 'dinner',
                sortable: true,
            }, 
            {
                name: 'Total Meal',
                selector: 'total_meal',
                sortable: true,
            }, 
            {
                name: 'Total Amount',
                selector: 'total_amount',
                sortable: true,
            },
            {
                name: 'Home Delivery',
                selector: 'is_parcel',
                sortable: true,
            }, 
            {
                name: 'Delivery Charge',
                selector: 'delivery_charge',
                sortable: true,
            },
            {
                name: 'Delivery Partner',
                selector: row => row.delivery_partner?.name || 'Awaiting assignment',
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
                width: '145px',
                minWidth: '145px',
                cell: row => row.status === 'Cancelled' ? (
                    <span className="text-muted">Cancelled</span>
                ) : row.status === 'Pending' ? (
                    <div className="table-action-group">
                        {row.order_editable && (
                            <button type="button" onClick={this.editIconOnClick.bind(this,row)} className="table-action-button table-action-success" title="Edit meal order" aria-label="Edit meal order">
                                <i className="fa fa-edit"/>
                            </button>
                        )}
                        {row.cancel_editable && (
                            <button type="button" onClick={async()=>{
                                if(await confirmAction({
                                    title: 'Cancel this meal order?',
                                    text: 'The cancelled order will remain in your history. You can place another order for this date.',
                                    confirmButtonText: 'Cancel order',
                                })) {
                                    this.cancelOrderOnClick(row.id);
                                }
                            }} className="table-action-button table-action-danger" title="Cancel meal order" aria-label="Cancel meal order">
                                <i className="fa fa-trash-alt"/>
                            </button>
                        )}
                        {!row.order_editable && !row.cancel_editable && (
                            <span className="text-muted" title="The meal editing deadline has passed">Deadline passed</span>
                        )}
                    </div>
                ) : <span className="text-muted">—</span>
            },
        ];
 	return(
 		<Fragment>
 			 <div className="container-fluid mt-3 animated zoomIn">
                                            <h3 className="text-danger text-center">Place Meal Order</h3><br/>
                                           <p className={undoBtn + " text-center text-success"} role="status">
                                               <strong>Order cancelled.</strong> <button type="button" className="btn btn-link btn-sm" onClick={this.restoreOrder}>Undo</button>
                                           </p>
                                            <center><button onClick={this.handleOpen} className="btn btn-info">Order Meal</button></center>
                                            <p className="text-center text-muted small mt-2">
                                                Lunch and dinner changes close at their configured times on the day before the meal date.
                                            </p>
                                            <hr className="bg-secondary"/>
                                            <div className="report-date-filters">
                                                <label>From <input value={from_date} onChange={(event)=>this.handleOrderDateFilterChange('from_date', event.target.value)} className="form-control form-control-sm" type="date"/></label>
                                                <label>To <input value={to_date} onChange={(event)=>this.handleOrderDateFilterChange('to_date', event.target.value)} className="form-control form-control-sm" type="date"/></label>
                                                <button type="button" onClick={this.resetOrderDateFilter} className="btn btn-sm btn-outline-secondary">Reset dates</button>
                                                {filterError && <p className="field-error w-100" role="alert">{filterError}</p>}
                                            </div>
                                                <ResponsiveDataTable
                                                    noHeader={true}
                                                    paginationPerPage={5}
                                                    pagination={true}
                                                    columns={columns}
                                                    data={this.state.dataTable}
                                                />

                </div>
                <Modal centered scrollable={true} animation={false} className="animated zoomIn" show={show} onHide={this.handleClose}>
                    <Modal.Header>
                        <strong><p className="text-danger">{this.state.modalTitle}</p></strong>
                    </Modal.Header>
                    <Modal.Body className="meal-order-modal">
                        <label className="form-label"><b>Your Name</b></label>
                        <input value={name} disabled className="form-control form-control-sm member-order-readonly" type="text"/>
                        <label className="form-label "><b>Your Token No</b></label>
                        <input value={token_no} disabled className="form-control form-control-sm member-order-readonly" type="text"/>
                        <label className="form-label"><b>Meal Order Date</b></label>
                        <input
                           value={meal_given_date}
                           onChange={this.onMealDateChange}
                           disabled={Boolean(editID)}
                           min={getNextMealDate()}
                           className={`form-control form-control-sm ${this.state.errors.meal_given_date ? 'is-invalid' : ''}`}
                           type="date"
                           required
                        />
                        {this.state.errors.meal_given_date && <p className="field-error" role="alert">{this.state.errors.meal_given_date}</p>}
                        <label className="form-label"><b>Meal quantities</b></label>
                        <div className="meal-quantity-grid">
                            <div className="meal-quantity-field">
                                <label className="form-label" htmlFor="member-order-lunch">Lunch</label>
                                <MealQuantityStepper
                                    id="member-order-lunch"
                                    label="lunch"
                                    value={lunch}
                                    invalid={Boolean(this.state.errors.lunch)}
                                    disabled={this.state.loadingOrder || (Boolean(editID) && !this.state.lunchEditable)}
                                    onChange={(value) => this.setState({
                                        lunch: value,
                                        errors: {...this.state.errors, lunch: '', meal: ''},
                                        formError: '',
                                    })}
                                />
                                {this.state.errors.lunch && <p id="member-order-lunch-error" className="field-error" role="alert">{this.state.errors.lunch}</p>}
                                {editID && !this.state.lunchEditable && <p className="text-muted small">Lunch editing deadline has passed.</p>}
                            </div>
                            <div className="meal-quantity-field">
                                <label className="form-label" htmlFor="member-order-dinner">Dinner</label>
                                <MealQuantityStepper
                                    id="member-order-dinner"
                                    label="dinner"
                                    value={dinner}
                                    invalid={Boolean(this.state.errors.dinner)}
                                    disabled={this.state.loadingOrder || (Boolean(editID) && !this.state.dinnerEditable)}
                                    onChange={(value) => this.setState({
                                        dinner: value,
                                        errors: {...this.state.errors, dinner: '', meal: ''},
                                        formError: '',
                                    })}
                                />
                                {this.state.errors.dinner && <p id="member-order-dinner-error" className="field-error" role="alert">{this.state.errors.dinner}</p>}
                                {editID && !this.state.dinnerEditable && <p className="text-muted small">Dinner editing deadline has passed.</p>}
                            </div>
                        </div>
                        {this.state.errors.meal && <p className="field-error" role="alert">{this.state.errors.meal}</p>}
                        <br/>
                        <label className="form-label"><b>Do you want to take home delivery?</b></label><br/>
                        <label><input type="radio" name="parcel" onClick={(e)=>this.parcelStatus('Yes')} checked={yes} disabled={Boolean(editID) && !this.state.detailsEditable}/> Yes</label><br/>
                        <label><input type="radio" name="parcel" onClick={(e)=>this.parcelStatus('No')} checked={no} disabled={Boolean(editID) && !this.state.detailsEditable}/> No</label><br/>
                        {yes && (
                            <p className="mt-1 mb-3 text-muted" role={this.state.deliveryConfigError ? 'alert' : 'status'}>
                                {editID && this.state.existingOrderIsParcel
                                    ? `Delivery charge for this order: ${this.state.delivery_charge} TK`
                                    : this.state.defaultDeliveryCharge !== null
                                        ? `Delivery charge: ${this.state.defaultDeliveryCharge} TK`
                                        : this.state.deliveryConfigError || 'Loading delivery charge...'}
                            </p>
                        )}
                        <label className="form-label"><b>Add Notes (If Any)</b></label><br/>
                        <textarea className={`form-control form-control-sm ${this.state.errors.notes ? 'is-invalid' : ''}`} aria-invalid={Boolean(this.state.errors.notes)} onChange={(e)=> {this.setState({notes:e.target.value, errors: {...this.state.errors, notes: ''}, formError: ''})}} value={notes} placeholder="Enter your notes.." disabled={Boolean(editID) && !this.state.detailsEditable}/>
                        {editID && !this.state.detailsEditable && <p className="text-muted small">Delivery details and notes are locked after the first meal cutoff.</p>}
                        {this.state.errors.notes && <p className="field-error" role="alert">{this.state.errors.notes}</p>}
                        {this.state.formError && <p className="field-error" role="alert">{this.state.formError}</p>}
                    </Modal.Body>
                    <Modal.Footer>
                        <Button className="btn-sm btn-danger" onClick={this.handleClose}>
                            Close
                        </Button>
                        <button
                            className="btn btn-sm btn-success"
                            onClick={this.onSubmitHandler}
                            disabled={
                                this.state.saving
                                || this.state.loadingOrder
                                || (Boolean(editID) && !this.state.lunchEditable && !this.state.dinnerEditable && !this.state.detailsEditable)
                            }
                        >
                            {this.state.loadingOrder ? 'Loading order...' : this.state.saving ? 'Saving...' : btnText}
                        </button>
                    </Modal.Footer>
                </Modal>
 		</Fragment>
 		)
 }
}
export default UserList;