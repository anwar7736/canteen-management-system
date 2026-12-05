import React, {Component, Fragment} from 'react';
import {Button, Modal, Form, Container} from 'react-bootstrap';
import SideBar from '../components/SideBar';
import ResponsiveDataTable from '../../components/ResponsiveDataTable';
import Axios from 'axios';
import cogoToast from '../../utils/cogoToast';
import { Navigate } from 'react-router-dom';
import API from './../api/api';
import confirmAction from '../../utils/confirmAction';
import Select2Field from '../../components/Select2Field';
import {getFieldErrors, getFormError} from '../../utils/formValidation';
import PasswordField from '../../components/PasswordField';
import TokenCard from '../../components/TokenCard';
import {FontAwesomeIcon} from '@fortawesome/react-fontawesome';
import {faPenToSquare, faTrashCan} from '@fortawesome/free-solid-svg-icons';
class CustomerPage extends Component {
	constructor(){
		super()
		this.state = {
			Data : [],
            action : '',
            name : '',
            username : '',
            password : '',
            token_no : '',
            email : '',
            phone : '',
            role : 'user',
            status : 'active',
            address : '',
            picture : '',
            token_no : '',
            selectedID : '',
            selectedIDs: [],
            clearSelectionToggle: false,
            deleting: false,
			addNewModal : false,          
            headerTitle : '',
            submitBtnText : '',
            isDisabled : true,
            previewImg : '',
            tokenPhoto : '',
            redirectStatus : false,
            mainDiv : '',
            token_view : 'd-none',
            errors : {},
            formError : '',
		}
	}
	componentDidMount(){
        let user = localStorage.getItem('login');
        if(user==null)
        {
            this.setState({redirectStatus: true});
        }

		Axios.get(API.AllMembers)
		.then(response=>{
            if(response.status==200){
                 this.setState({Data : response.data, isLoading:false});
            }
            else{
                this.setState({isLoading:false,isError:true})
            }
        })
        .catch(error=>{
            this.setState({isLoading:false, isError:true});
        })
	}

    resetForm=()=>{
        this.setState({
            name : '',
            token_no : '',
            username : '',
            email : '',
            phone : '',
            password : '',
            photo : '',
            previewImg : '',
            tokenPhoto : '',
            address : '',
            status : 'active',
            role : 'user',
            errors : {},
            formError : '',
        });
    }


    modalOpen=(action)=>{
        this.setState({action, errors: {}, formError: ''});
        if(action==='Insert')
        {
            this.resetForm();
            this.setState({submitBtnText: 'Submit', headerTitle : 'Add New Member', previewImg : 'd-none'});
        }

        else if(action==='Update')
        {
            this.setState({previewImg : ''});
            const id = this.state.selectedID;
            Axios.get(API.ViewMember + id)
            .then(response=>{
                if(response.status==200)
                {
                    this.setState({
                        name : response.data['name'],
                        username : response.data['username'],
                        password : '',
                        email : response.data['email'],
                        phone : response.data['phone'],
                        address : response.data['address'],
                        photo : response.data['photo'],
                        status : response.data['status'],
                        role : response.data['role'],
                        token_no : response.data['token_no'],

                    });
                }

                else
                {

                }
            })
            .catch(error=>{

            })

            this.setState({submitBtnText: 'Update', headerTitle : 'Edit Member'}); 
	}
    this.setState({addNewModal: true});
    }

	modalClose=()=>{
		this.setState({addNewModal: false});
	    this.resetForm();
	}

    onPhotoChange=(event)=>{
        this.setState({picture:event.target.files[0], errors: {...this.state.errors, picture: ''}, formError: ''})
    }

    SubmitForm=(event)=>{
        event.preventDefault();
    const {action, name, username, password, token_no, email, phone, role, status, address, picture} = this.state;
    const errors = {};
    if (!name.trim()) errors.name = 'Enter the member name.';
    if (!username.trim()) errors.username = 'Enter a username.';
    if (action === 'Insert' && !password) errors.password = 'Enter a password.';
    else if (password && password.length < 8) errors.password = 'Password must be at least 8 characters.';
    if (!email.trim()) errors.email = 'Enter an email address.';
    else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) errors.email = 'Enter a valid email address.';
    if (!phone.trim()) errors.phone = 'Enter a phone number.';
    if (!address.trim()) errors.address = 'Enter an address.';
    this.setState({errors, formError: ''});
    if (Object.keys(errors).length) return;

    const isInsert = action === 'Insert';
    this.setState({submitBtnText: isInsert ? 'Submitting...' : 'Updating...'});
    const myFormData = new FormData();
    if (!isInsert) {
        myFormData.append('id', this.state.selectedID);
        myFormData.append('token_no', token_no);
    }
    myFormData.append('name', name);
    myFormData.append('username', username);
    if (password) myFormData.append('password', password);
    myFormData.append('email', email);
    myFormData.append('phone', phone);
    myFormData.append('photo', picture || '');
    myFormData.append('address', address);
    myFormData.append('role', role);
    myFormData.append('status', status);

    Axios.post(isInsert ? API.AddMember : API.EditMember, myFormData)
        .then(response => {
            if (response.status === 200 && response.data == 1) {
                cogoToast.success(isInsert ? 'Member has been inserted' : 'Member has been updated');
                this.resetForm();
                this.modalClose();
                this.componentDidMount();
            } else {
                this.setState({
                    submitBtnText: isInsert ? 'Submit' : 'Update',
                    formError: typeof response.data === 'string' ? response.data : 'The member could not be saved.',
                });
            }
        })
        .catch(error => {
            const fieldErrors = getFieldErrors(error);
            this.setState({
                submitBtnText: isInsert ? 'Submit' : 'Update',
                errors: fieldErrors,
                formError: Object.keys(fieldErrors).length ? '' : getFormError(error),
            });
        });
}
	onDelete=async()=>{
        const ids = this.state.selectedIDs;
		if(ids.length && await confirmAction({
            title: `Delete ${ids.length} selected member${ids.length === 1 ? '' : 's'}?`,
            text: 'This action cannot be undone.',
            confirmButtonText: 'Delete selected',
        })){
            this.deleteMembers(ids);
		}
	}

    deleteMember=async(id)=>{
        if (await confirmAction({
            title: 'Delete this member?',
            text: 'This action cannot be undone.',
            confirmButtonText: 'Delete member',
        })) {
            this.deleteMembers([id]);
        }
    }

    deleteMembers=async(ids)=>{
        this.setState({deleting: true});
        const results = await Promise.allSettled(ids.map((id)=>Axios.get(API.DeleteMember + id)));
        const deletedIds = [];
        results.forEach((result, index)=>{
            if (result.status === 'fulfilled' && result.value.status === 200 && result.value.data == 1) {
                deletedIds.push(ids[index]);
            }
        });
        this.setState((state)=>({
            Data: state.Data.filter((member)=>!deletedIds.includes(member.id)),
            selectedID: '',
            selectedIDs: [],
            clearSelectionToggle: !this.state.clearSelectionToggle,
            isDisabled: true,
            token_view: 'd-none',
            deleting: false,
        }));
        if (deletedIds.length === ids.length) {
            cogoToast.success(ids.length === 1 ? 'Member has been deleted' : 'Selected members have been deleted');
        } else {
            cogoToast.error(`${deletedIds.length} of ${ids.length} members were deleted. Some deletions failed; refresh the list and try again.`);
            this.componentDidMount();
        }
    }

	imgCellFormat=(cell)=>{
		return cell
			? <img className="table-cell-img" src={cell} alt="Customer profile" />
			: <span className="table-cell-avatar-placeholder" aria-label="No profile picture">—</span>;
	}

    RedirectToLogin=()=>{
        if(this.state.redirectStatus===true)
        {
            return(
                <Navigate to="/admin/login" />
            )
        }
    }
    print=()=>{
        this.setState({mainDiv : 'd-none', token_view : ''}, ()=>{
            document.body.classList.add('printing-customer-token');
            window.addEventListener('afterprint', this.restoreAfterPrint, {once: true});
            window.print();
        });
    }

    restoreAfterPrint=()=>{
        document.body.classList.remove('printing-customer-token');
        this.setState({mainDiv : '', token_view : 'd-none'});
    }
    render() {

		const allData = this.state.Data;
        const {name, mainDiv, token_view, reg_date, username, password, token_no, email, phone, role, status, address, photo, previewImg, tokenPhoto} = this.state;
		const columns = [
         {name: 'Profile Picture', selector: row => row.photo, cell: row => this.imgCellFormat(row.photo), sortable: false},
		 {name: 'Token No.', selector: row => row.token_no, sortable: true},
         {name: 'Name', selector: row => row.name, sortable: true},
         {name: 'Email', selector: row => row.email, sortable: true},
         {name: 'Phone', selector: row => row.phone, sortable: true},
         {name: 'Status', selector: row => row.status, sortable: true},
         {
            name: 'Actions',
            selector: row => row.id,
            sortable: false,
            width: '104px',
            minWidth: '104px',
            cell: row => (
                <div className="table-action-group">
                    <button type="button" className="table-action-button table-action-success" title="Edit member" aria-label="Edit member" onClick={()=>this.setState({selectedID: row.id}, ()=>this.modalOpen('Update'))}>
                        <FontAwesomeIcon icon={faPenToSquare} aria-hidden="true" />
                    </button>
                    <button type="button" className="table-action-button table-action-danger" title="Delete member" aria-label="Delete member" onClick={()=>this.deleteMember(row.id)} disabled={this.state.deleting}>
                        <FontAwesomeIcon icon={faTrashCan} aria-hidden="true" />
                    </button>
                </div>
            ),
         },
		];
		const onSelectedRowsChange = ({selectedRows}) => {
            const selectedIDs = selectedRows.map((selected)=>selected.id);
            const selected = selectedRows.length === 1 ? selectedRows[0] : null;
		    const createdAt = selected?.created_at;
            this.setState({
                selectedIDs,
                selectedID: selected ? selected.id : '',
                isDisabled: selectedIDs.length === 0,
		        token_view: 'd-none',
		        name: selected?.name || '',
		        token_no: selected ? selected.token_no : '',
		        email: selected?.email || '',
		        phone: selected?.phone || '',
		        tokenPhoto: selected?.photo || '',
		        reg_date: typeof createdAt === 'string'
		            ? createdAt.slice(0, 10).split('-').reverse().join('-')
		            : '',
            });
        };

        return (
            <Fragment>
                <SideBar title="Customer">
                    <div className={mainDiv + " animated zoomIn"}>
                        <h2 className="text-center text-danger">All Customer List</h2>
                        <Button onClick={this.modalOpen.bind(this, 'Insert')} variant="success" className="btn-sm m-1">Add</Button>
                        {this.state.selectedIDs.length > 0 && (
                            <Button onClick={this.onDelete} variant="danger" className="btn-sm m-1" disabled={this.state.deleting}>
                                {this.state.deleting ? 'Deleting…' : `Delete selected (${this.state.selectedIDs.length})`}
                            </Button>
                        )}
                        {this.state.selectedIDs.length === 1 && (
                            <Button onClick={this.print} variant="primary" className="btn-sm m-1">Print Token</Button>
                        )}
                        <br/><br/>
                        <ResponsiveDataTable
                            keyField="id"
                            data={allData}
                            columns={columns}
                            pagination
                            selectableRows
                            clearSelectedRows={this.state.clearSelectionToggle}
                            onSelectedRowsChange={onSelectedRowsChange}
                        />
                   
                    </div>
                </SideBar>
                <Modal id="member-form-modal" centered scrollable={true} show={this.state.addNewModal} onHide={this.modalClose}>
                        <Modal.Header>
                            <h5 className="text-danger">{this.state.headerTitle}</h5>
                        </Modal.Header>
                        <Modal.Body>
                            <Form noValidate onSubmit={this.SubmitForm}>
                                <Form.Group >
                                    <Form.Label>Name </Form.Label>
                                    <Form.Control value={name} isInvalid={Boolean(this.state.errors.name)} aria-invalid={Boolean(this.state.errors.name)} onChange={(e)=>this.setState({name : e.target.value, errors: {...this.state.errors, name: ''}, formError: ''})} type="text" placeholder="Member Name..." />
                                    {this.state.errors.name && <Form.Control.Feedback type="invalid">{this.state.errors.name}</Form.Control.Feedback>}
                                </Form.Group>
                                <Form.Group className={previewImg}>
                                    <Form.Label>Token No. </Form.Label>
                                    <Form.Control value={token_no} isInvalid={Boolean(this.state.errors.token_no)} aria-invalid={Boolean(this.state.errors.token_no)} onChange={(e)=>this.setState({token_no : e.target.value, errors: {...this.state.errors, token_no: ''}, formError: ''})} type="text" placeholder="Member Token No...." />
                                    {this.state.errors.token_no && <Form.Control.Feedback type="invalid">{this.state.errors.token_no}</Form.Control.Feedback>}
                                </Form.Group>
                                <Form.Group >
                                    <Form.Label>Username</Form.Label>
                                    <Form.Control value={username} isInvalid={Boolean(this.state.errors.username)} aria-invalid={Boolean(this.state.errors.username)} onChange={(e)=>this.setState({username : e.target.value, errors: {...this.state.errors, username: ''}, formError: ''})} type="text" placeholder="Member Username..." />
                                    {this.state.errors.username && <Form.Control.Feedback type="invalid">{this.state.errors.username}</Form.Control.Feedback>}
                                </Form.Group>
                                <Form.Group >
                                    <Form.Label>Password</Form.Label>
                                    <PasswordField value={password} isInvalid={Boolean(this.state.errors.password)} aria-invalid={Boolean(this.state.errors.password)} onChange={(e)=>this.setState({password : e.target.value, errors: {...this.state.errors, password: ''}, formError: ''})} placeholder={this.state.action === 'Update' ? 'Leave blank to keep current password' : 'At least 8 characters'} autoComplete="new-password" />
                                    {this.state.errors.password && <Form.Control.Feedback type="invalid">{this.state.errors.password}</Form.Control.Feedback>}
                                </Form.Group>
                                <Form.Group >
                                    <Form.Label>Email</Form.Label>
                                    <Form.Control value={email} isInvalid={Boolean(this.state.errors.email)} aria-invalid={Boolean(this.state.errors.email)} onChange={(e)=>this.setState({email : e.target.value, errors: {...this.state.errors, email: ''}, formError: ''})} type="email" placeholder="Member Email..." />
                                    {this.state.errors.email && <Form.Control.Feedback type="invalid">{this.state.errors.email}</Form.Control.Feedback>}
                                </Form.Group> 
                                <Form.Group >
                                    <Form.Label>Phone</Form.Label>
                                    <Form.Control value={phone} isInvalid={Boolean(this.state.errors.phone)} aria-invalid={Boolean(this.state.errors.phone)} onChange={(e)=>this.setState({phone : e.target.value, errors: {...this.state.errors, phone: ''}, formError: ''})} type="text" placeholder="Member Phone Number..." />
                                    {this.state.errors.phone && <Form.Control.Feedback type="invalid">{this.state.errors.phone}</Form.Control.Feedback>}
                                </Form.Group> 
                                <Form.Group >
                                    <Form.Label>Role</Form.Label>
                                     <Select2Field dropdownParent="#member-form-modal .modal-content" value={role} onChange={(value)=>this.setState({role : value})} ariaLabel="Member role">
                                        <option value="user">User</option>
                                        <option value="admin">Admin</option>
                                     </Select2Field>
                                </Form.Group> 
                                <Form.Group >
                                    <Form.Label>Status</Form.Label>
                                    <Select2Field dropdownParent="#member-form-modal .modal-content" value={status} onChange={(value)=>this.setState({status : value})} ariaLabel="Member status">
                                        <option value="active">Active</option>
                                        <option value="inactive">Inactive</option>
                                     </Select2Field>
                                </Form.Group>
                                <Form.Group className="mb-3" controlId="exampleForm.ControlTextarea1">
                                    <Form.Label>Address</Form.Label>
                                    <Form.Control as="textarea" rows={2} value={address} isInvalid={Boolean(this.state.errors.address)} aria-invalid={Boolean(this.state.errors.address)} onChange={(e)=>this.setState({address : e.target.value, errors: {...this.state.errors, address: ''}, formError: ''})}/>
                                    {this.state.errors.address && <Form.Control.Feedback type="invalid">{this.state.errors.address}</Form.Control.Feedback>}
                                </Form.Group>

                                <Form.Group >
                                    <Form.Label>Profile Picture</Form.Label>
                                    <Form.Control onChange={this.onPhotoChange} isInvalid={Boolean(this.state.errors.picture || this.state.errors.photo)} aria-invalid={Boolean(this.state.errors.picture || this.state.errors.photo)} type="file" />
                                    {(this.state.errors.picture || this.state.errors.photo) && <Form.Control.Feedback type="invalid">{this.state.errors.picture || this.state.errors.photo}</Form.Control.Feedback>}
                                    {photo && <img className={`${previewImg} mt-3`} src={photo} width="100" height="100" alt="Profile preview"/>}
                                </Form.Group>

                                {this.state.formError && <p className="field-error" role="alert">{this.state.formError}</p>}
                                <Button disabled={this.state.submitBtnText === 'Submitting...' || this.state.submitBtnText === 'Updating...'} className="btn form-control mt-4" variant="info" type="submit">
                                    {this.state.submitBtnText}
                                </Button>

                            </Form>
                        </Modal.Body>
                        <Modal.Footer>
                            <Button variant="danger" size="sm" onClick={this.modalClose}>
                                Close
                            </Button>
                        </Modal.Footer>
                    </Modal>
                     <div className={token_view + " customer-token-print"}>
                        <TokenCard
                            shopName={localStorage.getItem('shop_name') || 'Smart CanteenAI'}
                            name={name}
                            tokenNo={token_no}
                            email={email}
                            phone={phone}
                            regDate={reg_date}
                            photo={tokenPhoto}
                        />
                     </div>
                {this.RedirectToLogin()}
            </Fragment>
        );
        
     }
    
}

export default CustomerPage;
