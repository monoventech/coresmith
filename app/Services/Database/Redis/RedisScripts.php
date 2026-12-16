<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Services\Database\Redis;

final class RedisScripts
{
    private const TOOLS = <<<'LUA'
        local ask = cjson.decode(ARGV[1])
        local hex = {}
        for i = 0, 255 do hex[string.char(i)] = string.format('%02x', i) end
        local function out(s) return (s:gsub('.', hex)) end
        local function raw(h) return (h:gsub('..', function(c) return string.char(tonumber(c, 16)) end)) end
        local function weight(key)
            local bytes = redis.pcall('MEMORY', 'USAGE', key, 'SAMPLES', 20)
            return type(bytes) == 'number' and bytes or -1
        end
        local function answer(head, lines)
            for _, line in ipairs(lines) do head[#head + 1] = line end
            return head
        end

        LUA;

    public const SIZES = "return {'ok', redis.call('INFO', 'keyspace')}";

    public const FIND = self::TOOLS . <<<'LUA'
        local cursor, seen, found, turns, exact = ask.cursor, {}, {}, 0, raw(ask.exact)
        local first = cursor == '0'
        local function add(key)
            if seen[key] or #key > ask.name then return end
            seen[key] = true
            local kind = redis.call('TYPE', key).ok
            if kind == 'none' or (ask.kind ~= '' and kind ~= ask.kind) then return end
            found[#found + 1] = out(key) .. ' ' .. kind .. ' ' .. redis.call('PTTL', key) .. ' ' .. weight(key)
        end
        if first and exact ~= '' then add(exact) end
        if not first then seen[exact] = exact ~= '' end
        repeat
            local scan = {'SCAN', cursor, 'COUNT', ask.step}
            if ask.match ~= '' then scan[5], scan[6] = 'MATCH', raw(ask.match) end
            local page = redis.call(unpack(scan))
            cursor = page[1]
            for _, key in ipairs(page[2]) do add(key) end
            turns = turns + 1
        until cursor == '0' or #found >= ask.most or turns >= ask.turns
        return answer({'ok', cursor, tostring(turns * ask.step)}, found)
        LUA;

    public const READ = self::TOOLS . <<<'LUA'
        local key = raw(ask.key)
        local kind = redis.call('TYPE', key).ok
        if kind == 'none' then return {'ok', 'none'} end
        local total, after, lines, bytes = 0, '', {}, weight(key)
        local function page(items) return math.max(1, math.min(ask.most, math.floor(ask.budget / math.max(1, bytes / math.max(1, items))))) end
        local function cut(s) return #s .. ' ' .. out(s:sub(1, ask.item)) end
        local function line(s) lines[#lines + 1] = s end
        if kind == 'string' then
            total = redis.call('STRLEN', key)
            line(total .. ' ' .. out(redis.call('GETRANGE', key, 0, ask.text - 1)))
        elseif kind == 'list' or kind == 'zset' then
            local from = tonumber(ask.after) or 0
            total = redis.call(kind == 'list' and 'LLEN' or 'ZCARD', key)
            local most = page(total)
            if kind == 'list' then
                for at, value in ipairs(redis.call('LRANGE', key, from, from + most - 1)) do line(#tostring(from + at - 1) .. ' ' .. out(tostring(from + at - 1)) .. ' ' .. cut(value)) end
            else
                local members = redis.call('ZRANGE', key, from, from + most - 1, 'WITHSCORES')
                for at = 1, #members, 2 do line(cut(members[at + 1]) .. ' ' .. cut(members[at])) end
            end
            if from + most < total then after = tostring(from + most) end
        elseif kind == 'hash' or kind == 'set' then
            total = redis.call(kind == 'hash' and 'HLEN' or 'SCARD', key)
            local some = redis.call(kind == 'hash' and 'HSCAN' or 'SSCAN', key, ask.after == '' and '0' or ask.after, 'COUNT', page(total))
            if some[1] ~= '0' then after = some[1] end
            for at = 1, #some[2], kind == 'hash' and 2 or 1 do
                line(kind == 'hash' and cut(some[2][at]) .. ' ' .. cut(some[2][at + 1]) or cut(some[2][at]))
            end
        elseif kind == 'stream' then
            total = redis.call('XLEN', key)
            local time, number = ask.after:match('^(%d+)-(%d+)$')
            local most = page(total)
            local entries = redis.call('XRANGE', key, time and time .. '-' .. string.format('%.0f', tonumber(number) + 1) or '-', '+', 'COUNT', most + 1)
            for turn = 1, math.min(most, #entries) do
                local parts, fields = {}, entries[turn][2]
                for at = 1, math.min(#fields, ask.most * 2), 2 do parts[#parts + 1] = fields[at]:sub(1, ask.item) .. ': ' .. fields[at + 1]:sub(1, ask.item) end
                line(cut(entries[turn][1]) .. ' ' .. cut(table.concat(parts, '\n')))
                after = entries[turn][1]
            end
            if #entries <= most then after = '' end
        end
        return answer({'ok', kind, tostring(redis.call('PTTL', key)), tostring(bytes), tostring(total), after == '' and '-' or after}, lines)
        LUA;

    public const DELETE = self::TOOLS . "return {'ok', tostring(redis.call('UNLINK', raw(ask.key)))}";

    public const EMPTY = "redis.call('FLUSHDB', 'ASYNC') return {'ok'}";

    public const RUN = <<<'BASH'
        IFS= read -r REDISCLI_AUTH
        if [ -n "$REDISCLI_AUTH" ]; then export REDISCLI_AUTH; else unset REDISCLI_AUTH; fi
        exec timeout -s INT -k 2 "$4" redis-cli -p "$1" -n "$2" --raw -x EVAL "$3" 0 2>&1
        BASH;
}
