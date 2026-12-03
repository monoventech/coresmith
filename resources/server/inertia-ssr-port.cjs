// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

const http = require('node:http')

const port = Number(process.env.INERTIA_SSR_PORT)

if (Number.isInteger(port) && port > 0 && port !== 13714) {
    const listen = http.Server.prototype.listen

    http.Server.prototype.listen = function (...args) {
        const [first] = args

        if (first !== null && typeof first === 'object' && Number(first.port) === 13714) {
            args[0] = { ...first, port, host: '127.0.0.1' }
        } else if (Number(first) === 13714) {
            args[0] = port
            args.splice(1, typeof args[1] === 'string' ? 1 : 0, '127.0.0.1')
        }

        return listen.apply(this, args)
    }
}
