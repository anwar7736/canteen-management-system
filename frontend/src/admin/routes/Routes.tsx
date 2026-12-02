import { Route, Routes } from 'react-router-dom';
import Home from '../pages/HomePage';
import Login from '../pages/LoginPage';
import EmailVerify from '../pages/EmailVerify';
import OTPVerify from '../pages/OTPVerify';
import ForgetPassword from '../pages/ForgetPassword';
import ChangePassword from '../pages/ChangePassword';
import CustomerPage from '../pages/CustomerPage';
import DailyMealItem from '../pages/DailyMealItem';
import SendNotification from '../pages/SendNotification';
import OrderDailyMeal from '../pages/OrderDailyMeal';
import Payment from '../pages/Payment';
import Notification from '../pages/Notification';
import NotificationDetail from '../pages/NotificationDetail';
import DayWiseMeal from '../pages/DayWiseMeal';
import DailyBazar from '../pages/DailyBazar';
import Settings from '../pages/Settings';
import Billing from '../pages/Billing';
import DeliveryManagement from '../pages/DeliveryManagement';
import SupportMessages from '../pages/SupportMessages';
import FaqManagement from '../pages/FaqManagement';
import MemberChats from '../pages/MemberChats';


import NotFound from '../pages/NotFound';

function AdminRoutes() {
  return (
    <Routes>
      <Route index element={<Home />} />
      <Route path="login" element={<Login />} />
      <Route path="email_verification" element={<EmailVerify />} />
      <Route path="otp_verification" element={<OTPVerify />} />
      <Route path="forget_password" element={<ForgetPassword />} />
      <Route path="changePassword" element={<ChangePassword />} />
      <Route path="customer" element={<CustomerPage />} />
      <Route path="daily_meal_item" element={<DailyMealItem />} />
      <Route path="send_notification" element={<SendNotification />} />
      <Route path="order_daily_meal" element={<OrderDailyMeal />} />
      <Route path="delivery_management" element={<DeliveryManagement />} />
      <Route path="support" element={<SupportMessages />} />
      <Route path="member-chats" element={<MemberChats />} />
      <Route path="faqs" element={<FaqManagement />} />
      <Route path="day_wise_meal_report" element={<DayWiseMeal />} />
      <Route path="make_payment" element={<Payment />} />
      <Route path="notification" element={<Notification />} />
      <Route path="notification/:notificationId" element={<NotificationDetail />} />
      <Route path="daily_bazar_cost" element={<DailyBazar />} />
      <Route path="settings" element={<Settings />} />
      <Route path="billing" element={<Billing />} />
      <Route path="*" element={<NotFound />} />
    </Routes>
  );
}

export default AdminRoutes;
