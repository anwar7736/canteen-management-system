import React, {Fragment} from 'react';
import {Navigate, useLocation} from 'react-router-dom';
import NavBar from '../components/Navbar';
import NotificationDetailView from '../components/NotificationDetailView';
import Footer from '../components/footer';

function NotificationDetailContent({backTo}) {
    return (
        <Fragment>
            <NavBar/>
            <div className="user-page-main">
                <NotificationDetailView backTo={backTo}/>
                <Footer/>
            </div>
        </Fragment>
    );
}

export default function NotificationDetailPage() {
    const location = useLocation();
    const isAuthenticated = Boolean(localStorage.getItem('login'));
    if (!isAuthenticated) return <Navigate to="/login" replace/>;
    return <NotificationDetailContent backTo={location.state?.backTo || '/all_notification'}/>;
}
