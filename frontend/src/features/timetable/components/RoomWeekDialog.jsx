import { Dialog, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import { COMPONENT_LABELS, dayLabel } from '../schedule'

// Everything one room holds during the week.
export default function RoomWeekDialog({ room, buildingName, lectures, days, onClose }) {
  return (
    <Dialog
      title={`${room.label}${room.room_name ? ` — ${room.room_name}` : ''} — ${buildingName}`}
      maxWidth="max-w-[960px]"
      onClose={onClose}
      footer={<button type="button" className={secondaryButton} onClick={onClose}>إغلاق</button>}
    >
      <div className="px-4 py-4 overflow-x-auto">
        <table className="w-full table-fixed border-collapse text-[12px]">
          <thead>
            <tr className="bg-text-dark text-white">
              <th className="w-[80px] p-2 font-bold">اليوم</th>
              <th className="p-2 font-bold text-right">المحاضرات حسب الوقت</th>
            </tr>
          </thead>
          <tbody>
            {days.map(day => (
              <tr key={day} className="border-b border-primary/10 align-top">
                <th scope="row" className="p-2 text-text-dark">{dayLabel(day)}</th>
                <td className="border-r border-primary/10 p-1.5">
                  <div className="flex flex-wrap gap-1.5">
                    {lectures.filter(lecture => lecture.room_id === room.room_id && lecture.day_of_week === day).map(lecture => (
                      <div key={lecture.timetable_entry_id} className="w-[190px] rounded-[8px] bg-primary/[0.06] border border-primary/12 px-2 py-1">
                        <div className="font-bold text-primary-dark" dir="ltr">{lecture.start_time} – {lecture.end_time}</div>
                        <div className="font-bold text-text-dark">{lecture.course_name}</div>
                        <div className="text-text-gray">{lecture.teacher_name ?? 'بلا مدرس'}</div>
                        <div className="text-text-light">{[lecture.college_name, lecture.level ? `سنة ${lecture.level}` : null, lecture.component_type === 'practical' ? COMPONENT_LABELS.practical : null, lecture.group_label].filter(Boolean).join(' · ')}</div>
                      </div>
                    ))}
                    {!lectures.some(lecture => lecture.room_id === room.room_id && lecture.day_of_week === day) && <span className="text-text-light">—</span>}
                  </div>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Dialog>
  )
}
