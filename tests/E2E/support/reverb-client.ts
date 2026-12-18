type PusherFrame = { event: string; channel?: string; data?: unknown }

const [address, origin] = process.argv.slice(2)

if (!address || !origin) {
    console.error('Usage: bun tests/E2E/support/reverb-client.ts ws://host:port/app/key?protocol=7 http://origin')
    process.exit(2)
}

const BunSocket = WebSocket as unknown as new (url: string, options: { headers: Record<string, string> }) => WebSocket
const socket = new BunSocket(address, { headers: { Origin: origin } })
const say = (line: string) => process.stdout.write(`${line}\n`)
const data = (frame: PusherFrame): Record<string, unknown> =>
    typeof frame.data === 'string'
        ? (JSON.parse(frame.data) as Record<string, unknown>)
        : ((frame.data ?? {}) as Record<string, unknown>)

socket.addEventListener('message', (message) => {
    const frame = JSON.parse(String(message.data)) as PusherFrame

    if (frame.event === 'pusher:connection_established') {
        say(`socket ${String(data(frame).socket_id)}`)
    } else if (frame.event === 'pusher_internal:subscription_succeeded') {
        say(`subscribed ${frame.channel ?? ''}`)
    } else if (frame.event === 'pusher:error') {
        say(`error ${JSON.stringify(data(frame))}`)
    } else if (frame.event === 'pusher:ping') {
        socket.send(JSON.stringify({ event: 'pusher:pong', data: {} }))
    } else if (!frame.event.startsWith('pusher')) {
        say(`event ${frame.event} ${frame.channel ?? ''}`)
    }
})

socket.addEventListener('close', (close) => {
    say(`closed ${close.code}`)
    process.exit(0)
})

for await (const line of console) {
    const request = JSON.parse(line) as { channel: string; auth: string; channel_data?: string }

    socket.send(JSON.stringify({ event: 'pusher:subscribe', data: request }))
}
