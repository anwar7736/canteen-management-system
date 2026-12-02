import SideBar from '../components/SideBar';
import SupportChat from '../../components/SupportChat';

export default function MemberChats() {
  return (
    <SideBar title="Member chats">
      <SupportChat panel="tenant-admin" />
    </SideBar>
  );
}
