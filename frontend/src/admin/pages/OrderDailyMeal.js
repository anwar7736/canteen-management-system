import React, {Component, Fragment} from 'react';
import {Button, Card, Col, Container, Modal, Row} from "react-bootstrap";
import ResponsiveDataTable from '../../components/ResponsiveDataTable';
import Axios from 'axios';
import API from './../api/api';
import {Navigate} from 'react-router-dom';
import cogoToast from '../../utils/cogoToast';
import SideBar from '../components/SideBar';
import confirmAction from '../../utils/confirmAction';
import {getFieldErrors, getFormError} from '../../utils/formValidation';
import Select2Field from '../../components/Select2Field';
import MealQuantityStepper from '../../components/MealQuantityStepper';
import {getCurrentMonthDateRange} from '../../utils/dateRange';

function getNextMealDate() {
    const date = new Date();
    date.setDate(date.getDate() + 1);
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

class OrderDailyMeal extends React.Component{
        state={
            dataTable : [],
            members: [],
            memberLoadError: '',
            deliveryPartners: [],
            defaultDeliveryCharge: 10,
            deliveryLoadError: '',
            delivery_partner_id: '',
            delivery_charge: '10',
            lunch : '1',
            dinner : '1',
            notes : '',
            show:false,
            deleteID:"",
            editID:"",
            user_id : "",
            token_no : "",
            ...getCurrentMonthDateRange(),
            filterError: '',
            meal_given_date: getNextMealDate(),
            modalTitle : 'Order Today Meal',
            btnText : 'Save Order',
            undoBtn : 'd-none',
            redirectStatus : false,
            yes : false,
            no  : true,
            errors : {},
            formError : '',
            saving : false,
            updatingStatusId: null,

        }
    componentDidMount(){
        let user = localStorage.getItem('login');
        if(user==null)
        {
            this.setState({redirectStatus: true});
        }

        window.addEventListener('tenant-data-changed', this.handleTenantDataChanged);
        this.loadMembers();
        this.loadDeliveryManagement();
         this.loadOrdersByDateRange();
     }

    componentWillUnmount(){
        window.removeEventListener('tenant-data-changed', this.handleTenantDataChanged);
    }

    handleTenantDataChanged=()=>{
        this.loadMembers();
        this.loadOrdersByDateRange();
    }

    loadMembers=()=>{
        Axios.get(API.AllMembers)
            .then(response=>{
                if (!Array.isArray(response.data)) {
                    this.setState({members: [], memberLoadError: 'Unable to load canteen members.'});
                    return;
                }
                const members = response.data.filter(member => member.role === 'user');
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

    loadDeliveryManagement=()=>{
        Axios.get(API.GetDeliveryManagement)
            .then(({data})=>{
                const deliveryPartners = Array.isArray(data.partners) ? data.partners : [];
                this.setState({
                    deliveryPartners,
                    defaultDeliveryCharge: Number(data.default_charge ?? 10),
                    delivery_charge: this.state.editID
                        ? this.state.delivery_charge
                        : String(data.default_charge ?? 10),
                    deliveryLoadError: '',
                });
            })
            .catch(error=>{
                this.setState({
                    deliveryPartners: [],
                    deliveryLoadError: getFormError(error, 'Unable to load delivery settings.'),
                });
            });
    }

    loadOrdersByDateRange=()=>{
         const {from_date, to_date} = this.state;
         if (!from_date || !to_date) {
             this.setState({filterError: 'Choose both dates to filter meal orders.'});
             return;
         }
         if (from_date > to_date) {
             this.setState({filterError: 'The start date must be on or before the end date.'});
             return;
         }

         this.setState({filterError: ''});
         Axios.get(API.GetTodayAllOrderInfo, {params: {from_date, to_date}})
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
        if (!token_no.trim()) errors.token_no = 'Select a member.';
        if (!meal_given_date) errors.meal_given_date = 'Choose a meal date.';
        if (yes && this.state.deliveryLoadError) errors.delivery_partner_id = 'Delivery settings could not be loaded.';
        if (yes && !this.state.delivery_partner_id) errors.delivery_partner_id = 'Select a delivery partner.';
        if (yes && (!Number.isInteger(Number(this.state.delivery_charge)) || Number(this.state.delivery_charge) < 0)) {
            errors.delivery_charge = 'Enter a whole delivery charge of 0 or more.';
        }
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
            myOrder.append('delivery_partner_id', yes ? this.state.delivery_partner_id : '');
            myOrder.append('delivery_charge', yes ? this.state.delivery_charge : '0');
            myOrder.append('notes', notes);
            myOrder.append('meal_given_date', meal_given_date);
           Axios.post(API.OrderDailyMeal, myOrder)
            .then(response=>{
                    if(response.status==200 && response.data==1)
                    {
                         this.resetForm();
                         this.handleClose();
                         cogoToast.success('Today order placed successfully');
                         this.loadOrdersByDateRange();

                    }
                    else{
                        this.setState({saving: false, formError: "Today's order has already been placed."});
                    }
                 })
                 .catch(error=>{
                    const fieldErrors = getFieldErrors(error, {token: 'token_no'});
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
            editOrder.append('delivery_partner_id', yes ? this.state.delivery_partner_id : '');
            editOrder.append('delivery_charge', yes ? this.state.delivery_charge : '0');
            editOrder.append('notes', notes);
            editOrder.append('meal_given_date', meal_given_date);
             Axios.post(API.ChangeOrderedMeal, editOrder)
                 .then(response=>{
                    if(response.status==200 && response.data==1)
                    {
                          this.resetForm();
                         this.handleClose();
                         cogoToast.success('Today order updated successfully');
                         this.loadOrdersByDateRange();

                    }
                    else{
                        this.setState({saving: false});
                        this.resetForm();
                        this.handleClose();
                         cogoToast.info('Nothing to Changes');
                    }
                 })
                 .catch(error=>{

                    const fieldErrors = getFieldErrors(error, {token: 'token_no'});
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
            token_no: '',
            lunch: '1',
            dinner: '1',
            yes: false,
            no: true,
            notes: '',
            delivery_partner_id: '',
            delivery_charge: String(this.state.defaultDeliveryCharge),
            btnText: 'Save Order',
            modalTitle: 'Order Today Meal',
            editID: '',
            deleteID: '',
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

    deleteIconOnClick=(id)=>{
                 localStorage.setItem('deleted_order_id', id);
                 const {token_no} = this.state;
                 Axios.get(API.DeleteTodayOrder + id)
                 .then(response=>{
                    if(response.status == 200)
                    {
                         this.setState({dataTable : [], undoBtn : ''});
                         setTimeout(()=>{
                             this.setState({undoBtn : 'd-none'});
                              localStorage.removeItem('deleted_order_id');
                             this.loadOrdersByDateRange();
                         },4000);
                    }
                    else{
                         cogoToast.error('Something went wrong!');
                    }
                     
                 })
                 .catch(error=>{
                     cogoToast.error('Something went wrong!');
                 })
            }

    changeMealStatus=(order)=>{
        const meal_status = order.status === 'Pending'
            ? 'Processing'
            : order.status === 'Processing'
                ? 'Completed'
                : null;
        if (!meal_status || this.state.updatingStatusId !== null) return;

        this.setState({updatingStatusId: order.id});
        Axios.post(API.ChangeMealStatus, {order_id: order.id, meal_status})
            .then(({data})=>{
                if (data !== 1) throw new Error('The meal order status could not be updated.');
                cogoToast.success(`Meal order marked ${meal_status.toLowerCase()}.`);
                this.loadOrdersByDateRange();
            })
            .catch(error=>{
                cogoToast.error(getFormError(error, 'Unable to update the meal order status.'));
            })
            .finally(()=>{
                this.setState({updatingStatusId: null});
            });
    }


    restoreOrder=()=>{
        const order_id = localStorage.getItem('deleted_order_id');
        Axios.get(API.RestoreTodayOrder + order_id)
                 .then(response=>{
                         this.loadOrdersByDateRange();
                        cogoToast.success('Your today order restored successfully');
                 })
                 .catch(error=>{
                    cogoToast.error('Something went wrong!');
                 })
    }

    editIconOnClick=(id)=>{
       this.handleOpen();
       this.setState({editID:id, modalTitle : 'Update Today Order', btnText : 'Update Order'})
       Axios.get(API.GetTodayOrderInfoByOrderId + id)
                 .then(response=>{
                         if(response.data[0].is_parcel==="Yes")
                         {
                            this.setState({yes : true, no : false});
                         }
                         else {
                             this.setState({yes : false, no : true});
                         }
                         this.setState({
                            lunch: response.data[0].lunch,
                            dinner: response.data[0].dinner,
                            notes: response.data[0].notes,
                            token_no : String(response.data[0].token_no || ''),
                            delivery_partner_id: String(response.data[0].delivery_partner_id || ''),
                            delivery_charge: String(response.data[0].delivery_charge ?? this.state.defaultDeliveryCharge),
                            meal_given_date: response.data[0].meal_given_date,
                        })
                 })
                 .catch(error=>{
                    cogoToast.error('Something went wrong!');
                 })

    }

    RedirectToLogin=()=>{
        if(this.state.redirectStatus===true)
        {
            return(
                <Navigate to="/admin/login" />
            )
        }
    }

    parcelStatus=(status)=>{
        if(status === 'Yes')
        {
            this.setState({
                yes: true,
                no: false,
                delivery_charge: this.state.yes
                    ? this.state.delivery_charge
                    : String(this.state.defaultDeliveryCharge),
            });
        }
        else
        {
            this.setState({yes: false, no: true, delivery_partner_id: '', delivery_charge: '0'});
        }
    }

 render(){
    const {lunch, dinner, notes, btnText, dataTable, members, memberLoadError, deliveryPartners, deliveryLoadError, defaultDeliveryCharge, delivery_partner_id, delivery_charge, yes, no, show, token_no, undoBtn, meal_given_date, editID, from_date, to_date, filterError} = this.state;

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
                name: 'Delivery Partner',
                selector: row => row.delivery_partner?.name || 'Unassigned',
                sortable: true,
            },
            {
                name: 'Delivery Charge',
                selector: 'delivery_charge',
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
                width: '156px',
                minWidth: '156px',
                cell: row => row.status === 'Completed' ? (
                    <span className="text-muted">Locked</span>
                ) : (
                    <div className="table-action-group">
                        <button
                            type="button"
                            onClick={()=>this.changeMealStatus(row)}
                            className="table-action-button table-action-success"
                            disabled={this.state.updatingStatusId === row.id}
                            title={row.status === 'Pending' ? 'Start processing' : 'Complete order'}
                            aria-label={row.status === 'Pending' ? 'Start processing' : 'Complete order'}
                        >
                            <i className={`fa ${row.status === 'Pending' ? 'fa-play' : 'fa-check'}`}/>
                        </button>
                        <button type="button" onClick={this.editIconOnClick.bind(this,row.id)} className="table-action-button table-action-success" title="Edit meal order" aria-label="Edit meal order">
                            <i className="fa fa-edit"/>
                        </button>
                        <button type="button" onClick={async()=>{
                            if(await confirmAction({title: 'Delete this order?', text: 'This action cannot be undone.', confirmButtonText: 'Delete order'})) {
                                this.deleteIconOnClick(row.id);
                            }
                        }} className="table-action-button table-action-danger" title="Delete meal order" aria-label="Delete meal order">
                            <i className="fa fa-trash-alt"/>
                        </button>
                    </div>
                )
            },
        ];
 	return(
 		<Fragment>
               <SideBar title="Order Daily Meal">
 			 <div className="container-fluid mt-3 animated zoomIn">
                                            <h3 className="text-danger text-center">Place Today Order</h3><br/>
                                           <p className= {undoBtn + " text-center text-success"} > <strong>Your today order has been deleted!</strong> <span className="text-danger" onClick={this.restoreOrder} style={{cursor:'pointer'}}>Undo</span></p>
                                            <center><button onClick={this.handleOpen} className="btn btn-info">Order Today Meal</button></center>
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
                                                    data={dataTable}
                                                />

                </div>
                <Modal id="admin-meal-order-modal" centered scrollable={true} animation={false} className="animated zoomIn" show={show} onHide={this.handleClose}>
                    <Modal.Header>
                        <strong><p className="text-danger">{this.state.modalTitle}</p></strong>
                    </Modal.Header>
                    <Modal.Body className="meal-order-modal">
                        <label className="form-label" htmlFor="admin-order-member"><b>Member</b></label>
                        <Select2Field
                            key={`member-options-${members.length}`}
                            id="admin-order-member"
                            value={String(token_no || '')}
                            onChange={(value)=> this.setState({
                                token_no: value,
                                errors: {...this.state.errors, token_no: ''},
                                formError: '',
                            })}
                            disabled={Boolean(editID) || members.length === 0}
                            dropdownParent="#admin-meal-order-modal .modal-content"
                            ariaLabel="Search member by name, token, mobile, or email"
                        >
                            <option value="" disabled>Search by name, token, mobile, or email</option>
                            {members.map(member => (
                                <option key={member.id} value={String(member.token_no)}>
                                    {[member.name, `Token ${member.token_no}`, member.phone, member.email].filter(Boolean).join(' · ')}
                                </option>
                            ))}
                        </Select2Field>
                        {this.state.errors.token_no && <p className="field-error" role="alert">{this.state.errors.token_no}</p>}
                        {memberLoadError && <p className="field-error" role="alert">{memberLoadError}</p>}
                        <label className="form-label"><b>Meal Order Date</b></label>
                        <input value={meal_given_date} onChange={this.onMealDateChange} disabled={Boolean(editID)} className={`form-control form-control-sm ${this.state.errors.meal_given_date ? 'is-invalid' : ''}`} type="date" required/>
                        {this.state.errors.meal_given_date && <p className="field-error" role="alert">{this.state.errors.meal_given_date}</p>}
                        <label className="form-label"><b>Meal quantities</b></label>
                        <div className="meal-quantity-grid">
                            <div className="meal-quantity-field">
                                <label className="form-label" htmlFor="admin-order-lunch">Lunch</label>
                                <MealQuantityStepper
                                    id="admin-order-lunch"
                                    label="lunch"
                                    value={lunch}
                                    invalid={Boolean(this.state.errors.lunch)}
                                    onChange={(value) => this.setState({
                                        lunch: value,
                                        errors: {...this.state.errors, lunch: '', meal: ''},
                                        formError: '',
                                    })}
                                />
                                {this.state.errors.lunch && <p id="admin-order-lunch-error" className="field-error" role="alert">{this.state.errors.lunch}</p>}
                            </div>
                            <div className="meal-quantity-field">
                                <label className="form-label" htmlFor="admin-order-dinner">Dinner</label>
                                <MealQuantityStepper
                                    id="admin-order-dinner"
                                    label="dinner"
                                    value={dinner}
                                    invalid={Boolean(this.state.errors.dinner)}
                                    onChange={(value) => this.setState({
                                        dinner: value,
                                        errors: {...this.state.errors, dinner: '', meal: ''},
                                        formError: '',
                                    })}
                                />
                                {this.state.errors.dinner && <p id="admin-order-dinner-error" className="field-error" role="alert">{this.state.errors.dinner}</p>}
                            </div>
                        </div>
                        {this.state.errors.meal && <p className="field-error" role="alert">{this.state.errors.meal}</p>}
                        <br/>
                        <label className="form-label"><b>Do you want to take home delivery?</b></label><br/>
                        <label><input type="radio" name="parcel" onClick={(e)=>this.parcelStatus('Yes')} checked={yes}/> Yes</label><br/>
                        <label><input type="radio" name="parcel" onClick={(e)=>this.parcelStatus('No')} checked={no}/> No</label><br/>
                        {yes && (
                            <Fragment>
                                <label className="form-label mt-2" htmlFor="admin-order-delivery-partner"><b>Delivery partner</b></label>
                                <Select2Field
                                    key={`delivery-partners-${deliveryPartners.length}`}
                                    id="admin-order-delivery-partner"
                                    value={delivery_partner_id}
                                    onChange={(value)=>this.setState({
                                        delivery_partner_id: value,
                                        errors: {...this.state.errors, delivery_partner_id: ''},
                                        formError: '',
                                    })}
                                    dropdownParent="#admin-meal-order-modal .modal-content"
                                    ariaLabel="Select a delivery partner"
                                >
                                    <option value="" disabled>Select a partner</option>
                                    {deliveryPartners.map(partner => (
                                        <option
                                            key={partner.id}
                                            value={String(partner.id)}
                                            disabled={partner.status !== 'active'}
                                        >
                                            {[partner.name, partner.phone, partner.status !== 'active' ? 'Inactive' : ''].filter(Boolean).join(' · ')}
                                        </option>
                                    ))}
                                </Select2Field>
                                {!deliveryPartners.some(partner => partner.status === 'active') && (
                                    <p className="field-error" role="alert">Add an active partner before placing a home-delivery order.</p>
                                )}
                                {this.state.errors.delivery_partner_id && <p className="field-error" role="alert">{this.state.errors.delivery_partner_id}</p>}
                                {deliveryLoadError && <p className="field-error" role="alert">{deliveryLoadError}</p>}
                                <label className="form-label mt-2" htmlFor="admin-order-delivery-charge"><b>Delivery charge (TK)</b></label>
                                <input
                                    id="admin-order-delivery-charge"
                                    type="number"
                                    min="0"
                                    step="1"
                                    value={delivery_charge}
                                    aria-invalid={Boolean(this.state.errors.delivery_charge)}
                                    className={`form-control ${this.state.errors.delivery_charge ? 'is-invalid' : ''}`}
                                    onChange={(event)=>this.setState({
                                        delivery_charge: event.target.value,
                                        errors: {...this.state.errors, delivery_charge: ''},
                                        formError: '',
                                    })}
                                />
                                {this.state.errors.delivery_charge && <p className="field-error" role="alert">{this.state.errors.delivery_charge}</p>}
                                <small className="text-muted">Canteen default: {defaultDeliveryCharge} TK. This order can use a different charge.</small>
                            </Fragment>
                        )}
                        <label className="form-label mt-2"><b>Add Notes (If Any)</b></label><br/>
                        <textarea onChange={(e)=> {this.setState({notes:e.target.value, errors: {...this.state.errors, notes: ''}, formError: ''})}} className={`form-control ${this.state.errors.notes ? 'is-invalid' : ''}`} aria-invalid={Boolean(this.state.errors.notes)} value={notes} placeholder="Enter your notes.."/>
                        {this.state.errors.notes && <p className="field-error" role="alert">{this.state.errors.notes}</p>}
                        {this.state.formError && <p className="field-error" role="alert">{this.state.formError}</p>}
                    </Modal.Body>
                    <Modal.Footer>
                        <Button className="btn-sm btn-danger" onClick={this.handleClose}>
                            Close
                        </Button>
                        <button className="btn btn-sm btn-success" onClick={this.onSubmitHandler} disabled={this.state.saving}>
                            {this.state.saving ? 'Saving...' : btnText}
                        </button>
                    </Modal.Footer>
                </Modal>
           </SideBar>
           {this.RedirectToLogin()}
 		</Fragment>
 		)
 }
}
export default OrderDailyMeal;