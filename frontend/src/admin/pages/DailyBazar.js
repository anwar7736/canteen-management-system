import React, {Component, Fragment} from 'react';
import {Button, Card, Col, Container, Modal, Row} from "react-bootstrap";
import ResponsiveDataTable from '../../components/ResponsiveDataTable';
import Axios from 'axios';
import API from './../api/api';
import cogoToast from '../../utils/cogoToast';
import {Navigate} from 'react-router-dom';
import SideBar from '../components/SideBar';
import confirmAction from '../../utils/confirmAction';
import {getFieldErrors, getFormError} from '../../utils/formValidation';
import {getCurrentMonthDateRange, getDhakaCurrentDate} from '../../utils/dateRange';


class DailyBazar extends React.Component{
        state={
            dataTable : [],
            allDataTable: [],
            token_no   : '',
            ...getCurrentMonthDateRange(),
            show : false,
            editID : '',
            date : getDhakaCurrentDate(),
            name : '',
            amount : '',
            redirectStatus : false,
            modalTitle : 'Add Bazar Cost',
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
             this.filterByDate();
     }

       resetForm=()=>{
            this.setState({...getCurrentMonthDateRange(), filterError: ''}, this.filterByDate);
        }

        clearForm=()=>{
            this.setState({modalTitle : 'Add Bazar Cost', btnText : 'Save', editID : '', date: getDhakaCurrentDate(), name : '', amount : '', errors: {}, formError: ''});
            this.componentDidMount();
        }

      filterByDate=()=>{
       const {from_date, to_date} = this.state;
       if (!from_date || !to_date) {
           this.setState({filterError: 'Choose both dates to filter market costs.'});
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

       Axios.post(API.GetBazarCostByDate, myData)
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
        this.setState({show:true});
    }

    deleteIconOnClick=(id)=>{
                 Axios.get(API.DeleteDailyBazarCost + "/" + id)
                 .then(response=>{
                    if(response.status == 200 && response.data == 1)
                    {
                             this.componentDidMount();
                             cogoToast.success('Bazar cost has been deleted');
                    }
                    else{
                         cogoToast.error('Bazar cost will not be deleted!');
                    }
                     
                 })
                 .catch(error=>{
                     cogoToast.error('Something went wrong!');
                 })
    }

    editIconOnClick=(id)=>{
       this.handleOpen();
       this.setState({editID:id, modalTitle : 'Edit Bazar Cost', btnText : 'Update'})
       Axios.get(API.GetBazarCostById + "/" + id)
                 .then(response=>{
                         this.setState({
                             date: response.data.date,
                            name: response.data.name,
                            amount: response.data.amount,
                        })
                 })
                 .catch(error=>{
                    
                 })

    }

    onSubmitHandler=()=>{
        const {editID, date, name, amount} = this.state;
      const errors = {};
      if (!date) errors.date = 'Choose a bazar date.';
      if (!name.trim()) errors.name = 'Enter the bazar item or details.';
      if (!amount) errors.amount = 'Enter the bazar cost.';
      this.setState({errors, formError: ''});
      if (Object.keys(errors).length) return;

        this.setState({btnText: editID ? 'Updating...' : 'Saving...'});
          let formData = new FormData;
        formData.append("date", date);
        formData.append("name", name);
        formData.append("amount", amount);

        if(editID == "")
        {
            Axios.post(API.AddDailyBazarCost, formData)
            .then(response=>{
                if(response.status == 200 && response.data == 1)
                {
                    this.clearForm();
                    this.handleClose();
                    cogoToast.success('New Bazar Cost Saved Successfully');
                }

                else{
                    this.setState({btnText: editID ? 'Update' : 'Save', formError: 'The bazar cost could not be saved.'});
                }
            })
            .catch(error=>{
                const fieldErrors = getFieldErrors(error);
                this.setState({
                    btnText: editID ? 'Update' : 'Save',
                    errors: fieldErrors,
                    formError: Object.keys(fieldErrors).length ? '' : getFormError(error),
                });
            })
        }

        else {
             formData.append("cost_id", editID);
             Axios.post(API.EditDailyBazarCost, formData)
                .then(response=>{
                    if(response.status == 200 && response.data == 1)
                    {
                        this.clearForm();
                        this.handleClose();
                        cogoToast.success('Bazar Cost Updated Successfully');
                    }

                    else{
                        this.setState({btnText: 'Update', formError: 'The bazar cost could not be updated.'});
                    }
                })
                .catch(error=>{
                    const fieldErrors = getFieldErrors(error);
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
    const {from_date, to_date, show, name , btnText, amount, isDisabled} = this.state;
  
     const costs = [
            {
                name: 'Bazar Date',
                selector: 'date',
                sortable: true,

            },  
            {
                name: 'Year',
                selector: 'year',
                sortable: true,

            }, 
            {
                name: 'Month',
                selector: 'month',
                sortable: false,
            },
            {
                name: 'Item / Details',
                selector: 'name',
                sortable: true,

            },
            {
                name: 'Amount',
                selector: 'amount',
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
                        <button type="button" onClick={this.editIconOnClick.bind(this,row.id)} className="table-action-button table-action-success" title="Edit market cost" aria-label="Edit market cost">
                            <i className="fa fa-edit"/>
                        </button>
                        <button type="button" onClick={async()=>{
                            if(await confirmAction({title: 'Delete this market cost?', text: 'This action cannot be undone.', confirmButtonText: 'Delete cost'})) {
                                this.deleteIconOnClick(row.id);
                            }
                        }} className="table-action-button table-action-danger" title="Delete market cost" aria-label="Delete market cost">
                            <i className="fa fa-trash-alt"/>
                        </button>
                    </div>
                )
            },
        ];

 	return(
 		<Fragment>
            <SideBar title="Daily Bazar Cost">
 			  <div className="container-fluid animated zoomIn transaction-preview">
                   <button onClick={this.handleOpen} className="btn btn-info mb-3">Add Bazar Cost</button>
                    <h3 className="heading-title text-danger text-center m-3">All Bazar Cost Statement</h3><hr/>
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
                        columns={costs}
                        data={this.state.dataTable}
                    />
                <br/>
                <br/>
                <br/>
            </SideBar>
            <Modal centered scrollable={true} animation={false} className="animated zoomIn" show={show} onHide={this.handleClose}>
                    <Modal.Header>
                        <strong><p className="text-danger">{this.state.modalTitle}</p></strong>
                    </Modal.Header>
                    <Modal.Body>
                        <label className="form-label" htmlFor="bazar-cost-date"><b>Bazar Date</b></label>
                        <input id="bazar-cost-date" value={this.state.date} aria-invalid={Boolean(this.state.errors.date)} onChange={(e)=> {this.setState({date:e.target.value, errors: {...this.state.errors, date: ''}, formError: ''})}} className={`form-control form-control-sm ${this.state.errors.date ? 'is-invalid' : ''}`} type="date"/>
                        {this.state.errors.date && <p className="field-error" role="alert">{this.state.errors.date}</p>}
                        <label className="form-label" htmlFor="bazar-cost-name"><b>Bazar Item / Details</b></label>
                        <input id="bazar-cost-name" value={name} aria-invalid={Boolean(this.state.errors.name)} onChange={(e)=> {this.setState({name:e.target.value, errors: {...this.state.errors, name: ''}, formError: ''})}} className={`form-control form-control-sm ${this.state.errors.name ? 'is-invalid' : ''}`} type="text" placeholder="e.g. Rice, vegetables, oil..."/>
                        {this.state.errors.name && <p className="field-error" role="alert">{this.state.errors.name}</p>}
                             <label className="form-label"><b>Total Bazar Cost</b></label>
                        <input value={amount} aria-invalid={Boolean(this.state.errors.amount)} onChange={(e)=> {this.setState({amount:e.target.value, errors: {...this.state.errors, amount: ''}, formError: ''})}} className={`form-control form-control-sm ${this.state.errors.amount ? 'is-invalid' : ''}`} type="number" min="0" step="0.01" placeholder="Enter amount..."/>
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
export default DailyBazar;