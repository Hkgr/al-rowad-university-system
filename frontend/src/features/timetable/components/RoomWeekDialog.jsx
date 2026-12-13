import { Dialog, secondaryButton } from '../../vice-presidency/components/GovernanceUi'
import { lecturesAt } from '../roomMap'
import { COMPONENT_LABELS, dayLabel } from '../schedule'

// Everything one room holds during the week.
export default function RoomWeekDialog({ room, buildingName, lectures, days, periods, onClose }) {
  return (
    <Dialog
      title={`${room.label}${room.room_name ? ` — ${room.room_name}` : ''} — ${buildingName}`}
      maxWidth="max-w-[960px]"
      onClose={onClose}
      footer={<button type="button" className={secondaryButton} onClick={onClose}>إغلاق</button>}
    >
      <div className="px-4 py-4 overflow-x-auto">
        <table className="w-full table-fixed border-collapse text-[12px]" style={{ minWidth: 90 + periods.length * 150 }}>
          <thead>
            <tr className="bg-text-dark text-white">
              <th className="w-[80px] p-2 font-bold">اليوم</th>
              {periods.map(period => <th key={period.period_number} className="p-2 font-bold">المحاضرة {period.period_number}<span className="block text-[11px] font-normal opacity-80" dir="ltr">{period.start_time} – {period.end_time}</span></th>)}
            </tr>
          </thead>
          <tbody>
            {days.map(day => (
              <tr key={day} className="border-b border-primary/10 align-top">
                <th scope="row" className="p-2 text-text-dark">{dayLabel(day)}</th>
                {periods.map(period => {
                  const found = lecturesAt(lectures, room.room_id, day, period.period_number)
                  return (
                    <td key={period.period_number} className="border-r border-primary/10 p-1.5">
                      {found.length === 0 ? <span className="text-text-light">—</span> : found.map(lecture => (
                        <div key={lecture.timetable_entry_id} className="mb-1 rounded-[8px] bg-primary/[0.06] border border-primary/12 px-2 py-1">
                          <div className="font-bold text-text-dark">{lecture.course_name}</div>
                          <div className="text-text-gray">{lecture.teacher_name ?? 'بلا مدرس'}</div>
                          <div className="text-text-light">{[lecture.college_name, lecture.level ? `سنة ${lecture.level}` : null, lecture.component_type === 'practical' ? COMPONENT_LABELS.practical : null, lecture.group_label].filter(Boolean).join(' · ')}</div>
                        </div>
                      ))}
                    </td>
                  )
                })}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Dialog>
  )
}
