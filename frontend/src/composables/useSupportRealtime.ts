import Echo from 'laravel-echo'
import { api } from '@/api/client'
import type { ApiResponse } from '@/api/types'

export interface SupportActivityPayload {
  ticket_id: number
  tenant_id: number
  activity: 'message' | 'status' | 'read' | 'platform_read' | 'assigned'
  sender_type: 'user' | 'platform_user'
  sender_id: number
}

export interface SupportTypingPayload {
  typing: boolean
  sender_type: 'user' | 'platform_user'
  sender_id: number
}

interface RealtimeConfig {
  enabled: boolean
  key: string
  host: string
  port: number
  force_tls: boolean
}

type SupportPrivateChannel = ReturnType<Echo<'reverb'>['private']>

export interface SupportLiveChannelSpec {
  name: string
  onActivity?: (activity: SupportActivityPayload) => void
  onTyping?: (typing: SupportTypingPayload) => void
  onError?: () => void
}

export interface SupportRealtimeConnection {
  echo: Echo<'reverb'>
  channels: Map<string, SupportPrivateChannel>
  close: () => void
}

export async function connectSupportRealtime(
  isPlatform: boolean,
  specs: SupportLiveChannelSpec[],
): Promise<SupportRealtimeConnection | null> {
  const configPath = isPlatform ? '/platform/support/realtime-config' : '/support/realtime-config'
  const authEndpoint = isPlatform
    ? '/platform/support/broadcasting/auth'
    : '/support/broadcasting/auth'
  const response = await api.get<ApiResponse<RealtimeConfig>>(configPath)
  const config = response.data.data

  if (!config.enabled) return null

  const { default: Pusher } = await import('pusher-js')
  const echo = new Echo({
    broadcaster: 'reverb',
    Pusher,
    key: config.key,
    wsHost: config.host,
    wsPort: config.port,
    wssPort: config.port,
    forceTLS: config.force_tls,
    enabledTransports: ['ws', 'wss'],
    enableStats: false,
    authorizer: (channel: { name: string }) => ({
      authorize: (
        socketId: string,
        callback: (error: Error | null, data: { auth: string; channel_data?: string; shared_secret?: string } | null) => void,
      ) => {
        api.post(authEndpoint, {
          socket_id: socketId,
          channel_name: channel.name,
        }).then((authResponse) => {
          callback(null, authResponse.data)
        }).catch((requestError: unknown) => {
          callback(requestError instanceof Error ? requestError : new Error('Channel authorization failed.'), null)
        })
      },
    }),
  })

  const channels = new Map<string, SupportPrivateChannel>()
  for (const spec of specs) {
    const channel = echo.private(spec.name)
    if (spec.onActivity) {
      channel.listen('.support.activity', (activity: SupportActivityPayload) => {
        spec.onActivity?.(activity)
      })
    }
    if (spec.onTyping) {
      channel.listenForWhisper('typing', (typing: SupportTypingPayload) => {
        spec.onTyping?.(typing)
      })
    }
    if (spec.onError) {
      channel.error(spec.onError)
    }
    channels.set(spec.name, channel)
  }

  return {
    echo,
    channels,
    close: () => echo.disconnect(),
  }
}
