import type { BookingTemplate } from '@/api/types'

export const bookingTemplateOptions: Array<{
  value: BookingTemplate
  label: string
  flow: string
  description: string
}> = [
  {
    value: 'service_first',
    label: 'Салон или клиника',
    flow: 'Услуга → филиал → специалист → время',
    description: 'Клиент сначала выбирает услугу, затем место и специалиста.',
  },
  {
    value: 'specialist_first',
    label: 'Сначала специалист',
    flow: 'Специалист → услуга → время',
    description: 'Филиал определяется по специалисту и показывается в его карточке.',
  },
  {
    value: 'any_available',
    label: 'Любой свободный специалист',
    flow: 'Услуга → филиал → время',
    description: 'Подходящего специалиста система назначит автоматически.',
  },
  {
    value: 'resource_first',
    label: 'Бронирование ресурсов',
    flow: 'Ресурс → дата и длительность → время',
    description: 'Для залов, кабинетов и других объектов с почасовым тарифом.',
  },
  {
    value: 'restaurant',
    label: 'Ресторан',
    flow: 'Заведение → гости → дата и время',
    description: 'Подберём свободный столик по количеству гостей.',
  },
]
