// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

import { once } from 'node:events'
import type { AddressInfo, Socket } from 'node:net'
import { createServer } from 'node:net'

export type MailFake = { port: number; mails: string[]; close: () => Promise<void> }

export async function startMailFake(refuses: 'AUTH' | 'MAIL' | null = null): Promise<MailFake> {
    const mails: string[] = []
    const sockets = new Set<Socket>()

    const server = createServer((socket) => {
        let buffer = ''
        let writing = false

        sockets.add(socket)
        socket.on('error', () => undefined)
        socket.on('close', () => sockets.delete(socket))
        socket.write('220 mail.test ESMTP\r\n')
        socket.on('data', (chunk) => {
            buffer += chunk.toString()

            for (;;) {
                const end = writing ? '\r\n.\r\n' : '\r\n'
                const at = buffer.indexOf(end)

                if (at < 0) {
                    return
                }

                const line = buffer.slice(0, at)
                buffer = buffer.slice(at + end.length)

                if (writing) {
                    mails.push(line)
                    writing = false
                    socket.write('250 2.0.0 Ok\r\n')
                    continue
                }

                const command = line.split(' ')[0].toUpperCase()

                if (command === refuses) {
                    socket.write(
                        command === 'AUTH'
                            ? '535 5.7.8 Authentication failed\r\n'
                            : "550 5.7.1 That address isn't allowed\r\n"
                    )
                } else if (command === 'EHLO') {
                    socket.write('250-mail.test\r\n250 AUTH PLAIN\r\n')
                } else if (command === 'AUTH') {
                    socket.write('235 Welcome\r\n')
                } else if (command === 'DATA') {
                    writing = true
                    socket.write('354 Go ahead\r\n')
                } else if (command === 'QUIT') {
                    socket.end('221 Bye\r\n')
                } else {
                    socket.write('250 Ok\r\n')
                }
            }
        })
    })

    server.listen(0, '127.0.0.1')
    await once(server, 'listening')

    return {
        port: (server.address() as AddressInfo).port,
        mails,
        close: async () => {
            sockets.forEach((socket) => socket.destroy())
            server.close()
            await once(server, 'close')
        }
    }
}
