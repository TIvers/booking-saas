import type {
  OrganizationHoursMode,
  OrganizationLocation,
  OrganizationWorkSchedule,
} from '@/api/types'

const weekdayNames = ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс']
const weekdayNumbers: Record<string, number> = {
  Mon: 1,
  Tue: 2,
  Wed: 3,
  Thu: 4,
  Fri: 5,
  Sat: 6,
  Sun: 7,
}

function defaultSchedule(): OrganizationWorkSchedule[] {
  return Array.from({ length: 7 }, (_, index) => ({
    weekday: index + 1,
    is_closed: index >= 5,
    start_time: index < 5 ? '10:00' : null,
    end_time: index < 5 ? '18:00' : null,
    lunch_start_time: null,
    lunch_end_time: null,
  }))
}

function scheduleFor(location: OrganizationLocation, weekday: number): OrganizationWorkSchedule {
  const schedules = location.work_schedules?.length ? location.work_schedules : defaultSchedule()
  return schedules.find((schedule) => schedule.weekday === weekday) ?? {
    weekday,
    is_closed: true,
    start_time: null,
    end_time: null,
    lunch_start_time: null,
    lunch_end_time: null,
  }
}

function timeText(schedule: OrganizationWorkSchedule): string {
  if (schedule.is_closed || !schedule.start_time || !schedule.end_time) return 'Выходной'

  const start = schedule.start_time.slice(0, 5)
  const end = schedule.end_time.slice(0, 5)
  if (
    schedule.lunch_start_time
    && schedule.lunch_end_time
    && schedule.lunch_start_time > schedule.start_time
    && schedule.lunch_end_time < schedule.end_time
  ) {
    return `${start}–${schedule.lunch_start_time.slice(0, 5)}, ${schedule.lunch_end_time.slice(0, 5)}–${end}`
  }

  return `${start}–${end}`
}

function weekdayRange(start: number, end: number): string {
  return start === end ? weekdayNames[start - 1] : `${weekdayNames[start - 1]}–${weekdayNames[end - 1]}`
}

function weekdaysWeekends(location: OrganizationLocation): string[] {
  const days = Array.from({ length: 7 }, (_, index) => ({
    weekday: index + 1,
    hours: timeText(scheduleFor(location, index + 1)),
  }))
  const lines: string[] = []
  let start = 1
  let hours = days[0].hours

  for (let weekday = 2; weekday <= 8; weekday++) {
    const nextHours = days[weekday - 1]?.hours
    if (weekday <= 7 && nextHours === hours) continue
    lines.push(`${weekdayRange(start, weekday - 1)}: ${hours}`)
    if (weekday <= 7) {
      start = weekday
      hours = nextHours ?? ''
    }
  }

  return lines
}

function localDay(now: Date, timezone: string): { weekday: number; date: Date } {
  const weekdayName = new Intl.DateTimeFormat('en-US', { weekday: 'short', timeZone: timezone }).format(now)
  const parts = new Intl.DateTimeFormat('en-CA', {
    day: '2-digit',
    month: '2-digit',
    timeZone: timezone,
    year: 'numeric',
  }).formatToParts(now)
  const values = Object.fromEntries(parts.map((part) => [part.type, part.value]))
  const date = new Date(Date.UTC(Number(values.year), Number(values.month) - 1, Number(values.day)))

  return { weekday: weekdayNumbers[weekdayName], date }
}

function todayTomorrow(location: OrganizationLocation, now: Date): string[] {
  const timezone = location.timezone || 'UTC'
  const today = localDay(now, timezone)
  const tomorrowDate = new Date(today.date)
  tomorrowDate.setUTCDate(tomorrowDate.getUTCDate() + 1)
  const tomorrowWeekday = (today.weekday % 7) + 1
  const formatDate = (date: Date): string => new Intl.DateTimeFormat('ru-RU', {
    day: 'numeric',
    month: 'long',
    timeZone: 'UTC',
  }).format(date)

  return [
    `Сегодня, ${formatDate(today.date)}: ${timeText(scheduleFor(location, today.weekday))}`,
    `Завтра, ${formatDate(tomorrowDate)}: ${timeText(scheduleFor(location, tomorrowWeekday))}`,
  ]
}

export function organizationHoursLines(
  location: OrganizationLocation,
  mode: Exclude<OrganizationHoursMode, 'manual'>,
  now = new Date(),
): string[] {
  return mode === 'today_tomorrow'
    ? todayTomorrow(location, now)
    : weekdaysWeekends(location)
}
