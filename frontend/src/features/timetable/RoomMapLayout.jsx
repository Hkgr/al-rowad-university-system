import { FaHome } from 'react-icons/fa'
import DashboardLayout from '../../components/layout/DashboardLayout'
import { getIdentity, landingRoute } from '../auth/auth'

// The room map belongs to everyone, so its sidebar only offers the way back to
// the viewer's own portal (the map's link itself comes from DashboardLayout).
export default function RoomMapLayout() {
  const home = landingRoute(getIdentity())
  const nav = home && home !== '/forbidden'
    ? [{ label: 'الرئيسية', items: [{ to: home, Icon: FaHome, ar: 'بوابتي', en: 'My portal', end: true }] }]
    : []

  return <DashboardLayout nav={nav} appTitle="مخطط القاعات" />
}
