import { FaCalendarAlt, FaDoorOpen } from 'react-icons/fa'
import { PERMISSIONS } from '../auth/auth'

// مدير الشؤون الإدارية — weekly timetables.
const timetableNav = [
  {
    label: 'جداول الدوام',
    items: [
      { to: '/timetable/schedule', Icon: FaCalendarAlt, ar: 'جدول الدوام', en: 'Weekly schedule', allPermissions: [PERMISSIONS.timetableManage] },
      { to: '/timetable', Icon: FaDoorOpen, ar: 'القاعات والمخابر', en: 'Rooms', end: true, allPermissions: [PERMISSIONS.timetableManage] },
    ],
  },
]

export default timetableNav
