import React, {Component, Fragment} from 'react';
import {Button, Card, Form, Modal} from 'react-bootstrap';
import Axios from 'axios';
import API from './../api/api';
import SideBar from '../components/SideBar';
import ResponsiveDataTable from '../../components/ResponsiveDataTable';
import cogoToast from '../../utils/cogoToast';
import {getFieldErrors, getFormError} from '../../utils/formValidation';

class DeliveryManagement extends Component {
    state = {
        defaultCharge: '10',
        partners: [],
        loading: true,
        savingCharge: false,
        showPartnerModal: false,
        editingPartnerId: '',
        partnerName: '',
        partnerPhone: '',
        partnerStatus: 'active',
        savingPartner: false,
        errors: {},
        formError: '',
    }

    componentDidMount() {
        this.loadManagement();
    }

    loadManagement = () => {
        Axios.get(API.GetDeliveryManagement)
            .then(({data}) => {
                this.setState({
                    defaultCharge: String(data.default_charge ?? 10),
                    partners: Array.isArray(data.partners) ? data.partners : [],
                    loading: false,
                });
            })
            .catch((error) => {
                this.setState({loading: false});
                cogoToast.error(getFormError(error, 'Unable to load delivery settings.'));
            });
    }

    saveDefaultCharge = (event) => {
        event.preventDefault();
        const charge = Number(this.state.defaultCharge);
        const errors = {};
        if (!Number.isInteger(charge) || charge < 0 || charge > 1000000) {
            errors.default_charge = 'Enter a whole amount between 0 and 1,000,000.';
        }
        this.setState({errors, formError: ''});
        if (Object.keys(errors).length) return;

        this.setState({savingCharge: true});
        Axios.put(API.SaveDeliverySettings, {default_charge: charge})
            .then(({data}) => {
                this.setState({
                    defaultCharge: String(data.default_charge),
                    savingCharge: false,
                });
                cogoToast.success('Default delivery charge updated.');
            })
            .catch((error) => {
                const fieldErrors = getFieldErrors(error);
                this.setState({
                    errors: fieldErrors,
                    savingCharge: false,
                    formError: Object.keys(fieldErrors).length ? '' : getFormError(error),
                });
            });
    }

    openPartnerModal = (partner = null) => {
        this.setState({
            showPartnerModal: true,
            editingPartnerId: partner ? partner.id : '',
            partnerName: partner ? partner.name : '',
            partnerPhone: partner ? partner.phone : '',
            partnerStatus: partner ? partner.status : 'active',
            errors: {},
            formError: '',
        });
    }

    closePartnerModal = () => {
        if (this.state.savingPartner) return;
        this.setState({showPartnerModal: false});
    }

    savePartner = (event) => {
        event.preventDefault();
        const {editingPartnerId, partnerName, partnerPhone, partnerStatus} = this.state;
        const errors = {};
        if (!partnerName.trim()) errors.name = 'Enter the delivery partner name.';
        if (!partnerPhone.trim()) errors.phone = 'Enter a contact number.';
        this.setState({errors, formError: ''});
        if (Object.keys(errors).length) return;

        const payload = {
            name: partnerName.trim(),
            phone: partnerPhone.trim(),
            status: partnerStatus,
        };
        this.setState({savingPartner: true});
        const request = editingPartnerId
            ? Axios.put(`${API.UpdateDeliveryPartner}${editingPartnerId}`, payload)
            : Axios.post(API.AddDeliveryPartner, payload);
        request
            .then(() => {
                this.setState({showPartnerModal: false, savingPartner: false});
                cogoToast.success(editingPartnerId ? 'Delivery partner updated.' : 'Delivery partner added.');
                this.loadManagement();
            })
            .catch((error) => {
                const fieldErrors = getFieldErrors(error);
                this.setState({
                    errors: fieldErrors,
                    savingPartner: false,
                    formError: Object.keys(fieldErrors).length ? '' : getFormError(error),
                });
            });
    }

    render() {
        const columns = [
            {name: 'Partner', selector: 'name', sortable: true},
            {name: 'Mobile', selector: 'phone', sortable: true},
            {name: 'Status', selector: 'status', sortable: true},
            {
                name: 'Action',
                selector: 'id',
                sortable: false,
                width: '72px',
                minWidth: '72px',
                cell: (partner) => (
                    <button
                        type="button"
                        className="table-action-button table-action-success"
                        onClick={() => this.openPartnerModal(partner)}
                        title={`Edit ${partner.name}`}
                        aria-label={`Edit ${partner.name}`}
                    >
                        <i className="fa fa-edit"/>
                    </button>
                ),
            },
        ];

        return (
            <Fragment>
                <SideBar title="Delivery management">
                    <div className="container-fluid mt-4">
                        <h3 className="heading-title text-center">Home delivery</h3>
                        <p className="text-center text-muted">
                            Manage the delivery fee and the partners available for this canteen.
                        </p>
                        <Card className="mb-4">
                            <Card.Body>
                                <Form noValidate onSubmit={this.saveDefaultCharge}>
                                    <Form.Group className="mb-3" controlId="default-delivery-charge">
                                        <Form.Label><b>Default delivery charge (TK)</b></Form.Label>
                                        <Form.Control
                                            type="number"
                                            min="0"
                                            max="1000000"
                                            step="1"
                                            value={this.state.defaultCharge}
                                            isInvalid={Boolean(this.state.errors.default_charge)}
                                            onChange={(event) => this.setState({
                                                defaultCharge: event.target.value,
                                                errors: {...this.state.errors, default_charge: ''},
                                                formError: '',
                                            })}
                                        />
                                        <Form.Control.Feedback type="invalid">
                                            {this.state.errors.default_charge}
                                        </Form.Control.Feedback>
                                    </Form.Group>
                                    <Button type="submit" variant="success" disabled={this.state.savingCharge}>
                                        {this.state.savingCharge ? 'Saving...' : 'Save charge'}
                                    </Button>
                                    {this.state.formError && !this.state.showPartnerModal && (
                                        <p className="field-error" role="alert">{this.state.formError}</p>
                                    )}
                                </Form>
                            </Card.Body>
                        </Card>

                        <Card>
                            <Card.Body>
                                <div className="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
                                    <div>
                                        <h5 className="mb-1">Delivery partners</h5>
                                        <p className="mb-0 text-muted">Inactive partners remain on older orders but cannot be assigned to new ones.</p>
                                    </div>
                                    <Button variant="primary" onClick={() => this.openPartnerModal()}>
                                        Add partner
                                    </Button>
                                </div>
                                {this.state.loading ? (
                                    <p role="status">Loading delivery settings...</p>
                                ) : (
                                    <ResponsiveDataTable
                                        noHeader={true}
                                        pagination={true}
                                        paginationPerPage={5}
                                        columns={columns}
                                        data={this.state.partners}
                                    />
                                )}
                            </Card.Body>
                        </Card>
                    </div>

                    <Modal centered show={this.state.showPartnerModal} onHide={this.closePartnerModal}>
                        <Form noValidate onSubmit={this.savePartner}>
                            <Modal.Header closeButton>
                                <Modal.Title>{this.state.editingPartnerId ? 'Edit delivery partner' : 'Add delivery partner'}</Modal.Title>
                            </Modal.Header>
                            <Modal.Body>
                                <Form.Group className="mb-3" controlId="delivery-partner-name">
                                    <Form.Label>Partner name</Form.Label>
                                    <Form.Control
                                        value={this.state.partnerName}
                                        isInvalid={Boolean(this.state.errors.name)}
                                        onChange={(event) => this.setState({
                                            partnerName: event.target.value,
                                            errors: {...this.state.errors, name: ''},
                                            formError: '',
                                        })}
                                    />
                                    <Form.Control.Feedback type="invalid">{this.state.errors.name}</Form.Control.Feedback>
                                </Form.Group>
                                <Form.Group className="mb-3" controlId="delivery-partner-phone">
                                    <Form.Label>Mobile number</Form.Label>
                                    <Form.Control
                                        value={this.state.partnerPhone}
                                        isInvalid={Boolean(this.state.errors.phone)}
                                        onChange={(event) => this.setState({
                                            partnerPhone: event.target.value,
                                            errors: {...this.state.errors, phone: ''},
                                            formError: '',
                                        })}
                                    />
                                    <Form.Control.Feedback type="invalid">{this.state.errors.phone}</Form.Control.Feedback>
                                </Form.Group>
                                {this.state.editingPartnerId && (
                                    <Form.Group className="mb-3" controlId="delivery-partner-status">
                                        <Form.Label>Status</Form.Label>
                                        <Form.Select
                                            value={this.state.partnerStatus}
                                            onChange={(event) => this.setState({partnerStatus: event.target.value})}
                                        >
                                            <option value="active">Active</option>
                                            <option value="inactive">Inactive</option>
                                        </Form.Select>
                                    </Form.Group>
                                )}
                                {this.state.formError && <p className="field-error" role="alert">{this.state.formError}</p>}
                            </Modal.Body>
                            <Modal.Footer>
                                <Button variant="secondary" onClick={this.closePartnerModal} disabled={this.state.savingPartner}>
                                    Cancel
                                </Button>
                                <Button type="submit" variant="success" disabled={this.state.savingPartner}>
                                    {this.state.savingPartner ? 'Saving...' : 'Save partner'}
                                </Button>
                            </Modal.Footer>
                        </Form>
                    </Modal>
                </SideBar>
            </Fragment>
        );
    }
}

export default DeliveryManagement;
