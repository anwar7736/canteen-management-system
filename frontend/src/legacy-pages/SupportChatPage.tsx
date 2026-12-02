import React from 'react';
import { Navigate } from 'react-router-dom';
import NavBar from '../components/Navbar';
import Footer from '../components/footer';
import SupportChat from '../components/SupportChat';

export default function SupportChatPage() {
  if (!localStorage.getItem('login')) return <Navigate to="/login" replace />;

  return (
    <>
      <NavBar />
      <div className="user-page-main">
        <SupportChat panel="member" />
        <Footer />
      </div>
    </>
  );
}
