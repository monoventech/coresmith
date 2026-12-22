<?php

declare(strict_types=1);

use App\Models\Application;
use App\Models\Server;
use App\Services\Detection\RepositoryAccess;
use App\Services\Detection\RepositoryReader;
use App\Services\Git\DeployKeyManager;
use App\Services\SSH\Contracts\SSHTransport;
use App\Services\SSH\Phpseclib3Transport;
use App\Services\SSH\SSHConnection;
use App\Services\SSH\SSHConnectionManager;

const LIVE_READ_SETUP = <<<'BASH'
set -e
u=coresmith-live-git
id "$u" >/dev/null 2>&1 || useradd -m -s "$(command -v git-shell)" "$u"
home=$(getent passwd "$u" | cut -d: -f6)
install -d -m 700 -o "$u" -g "$u" "$home/.ssh"
cat > "$home/.ssh/authorized_keys"
if [ ! -f /root/.ssh/id_ed25519 ]; then
  install -d -m 700 /root/.ssh
  ssh-keygen -q -t ed25519 -N '' -C coresmith-live-decoy -f /root/.ssh/id_ed25519
  echo 1 > "$home/decoy"
fi
cat /root/.ssh/id_ed25519.pub >> "$home/.ssh/authorized_keys"
if [ ! -e /root/.ssh/config ]; then
  printf 'Host *\n  IdentityAgent none\n' > /root/.ssh/config
  echo 1 > "$home/config"
fi
rm -rf "$home/shop.git"
src=$(mktemp -d)
git -C "$src" init -q --initial-branch=main
printf '{"require":{"laravel/framework":"^13.0"}}\n' > "$src/composer.json"
: > "$src/artisan"
git -C "$src" add -A
git -C "$src" -c user.name=Coresmith -c user.email=live@example.invalid commit -qm start
git clone -q --bare "$src" "$home/shop.git"
git -C "$home/shop.git" config uploadpack.allowFilter true
git -C "$home/shop.git" config uploadpack.allowAnySHA1InWant true
chown -R "$u:$u" "$home"
rm -rf "$src"
BASH;

const LIVE_READ_PLANT = <<<'BASH'
set -e
d=/etc/coresmith/deploy-keys
install -d -m 700 -o root -g root "$d"
for f in read-abcdefghij0123456789 read-abcdefghij0123456789.git-token read-me read-0123456789abcdefghij read-abcdefghij0123456789.poll; do install -m 600 /dev/null "$d/$f"; done
BASH;

const LIVE_READ_TEARDOWN = <<<'BASH'
d=/etc/coresmith/deploy-keys
rm -f "$d/read-abcdefghij0123456789" "$d/read-abcdefghij0123456789.git-token" "$d/read-me" "$d/read-0123456789abcdefghij" "$d/read-abcdefghij0123456789.poll"
u=coresmith-live-git
home=$(getent passwd "$u" | cut -d: -f6)
if [ -n "$home" ] && [ "$(cat "$home/decoy" 2>/dev/null)" = 1 ]; then rm -f /root/.ssh/id_ed25519 /root/.ssh/id_ed25519.pub; fi
if [ -n "$home" ] && [ "$(cat "$home/config" 2>/dev/null)" = 1 ]; then rm -f /root/.ssh/config; fi
for i in $(seq 1 50); do pkill -u "$u" 2>/dev/null || break; sleep 0.1; done
userdel -r "$u" 2>/dev/null
true
BASH;

function liveReadSettings(): ?array
{
    $host = (string) getenv('CORESMITH_LIVE_READ_SSH_HOST');
    $user = (string) getenv('CORESMITH_LIVE_READ_SSH_USER');
    $key = (string) getenv('CORESMITH_LIVE_READ_SSH_KEY');

    if ($host === '' || $user === '' || $key === '' || !is_readable($key)) {
        return null;
    }

    return ['host' => $host, 'port' => (int) (getenv('CORESMITH_LIVE_READ_SSH_PORT') ?: 22), 'user' => $user, 'key' => (string) file_get_contents($key)];
}

function liveReadLeftovers(SSHConnection $connection): string
{
    return $connection->execute('pgrep -a ssh-agent; ls -d /tmp/coresmith-read.* /tmp/ssh-* /root/.ssh/agent/* 2>/dev/null; true', sudo: true)->output;
}

beforeEach(function () {
    if (liveReadSettings() === null) {
        $this->markTestSkipped('No live server configured for repository reads. Set CORESMITH_LIVE_READ_SSH_HOST, CORESMITH_LIVE_READ_SSH_USER and CORESMITH_LIVE_READ_SSH_KEY (a private key file), and optionally CORESMITH_LIVE_READ_SSH_PORT, for a server where that user has sudo and git is installed.');
    }

    $this->app->bind(SSHTransport::class, Phpseclib3Transport::class);
});

test('a real server reads a git@ repository with a key only the read holds, whatever root\'s ssh settings say, never falls back to root\'s own key, clears older reads\' key files and keeps nothing', function () {
    $settings = (array) liveReadSettings();
    $server = Server::factory()->create(['name' => 'live-01', 'ip_address' => $settings['host'], 'ssh_port' => $settings['port'], 'ssh_user' => $settings['user'], 'ssh_private_key' => $settings['key'], 'host_key_fingerprint' => null]);
    $connection = app(SSHConnectionManager::class)->for($server);
    $app = fn(string $slug): Application => app(DeployKeyManager::class)->ensure(Application::factory()->for($server)->create(['slug' => $slug, 'repository_url' => 'coresmith-live-git@127.0.0.1:shop.git', 'repository_branch' => 'main']));
    $shop = $app('live-shop');
    $stranger = $app('live-stranger');
    $app('read-0123456789abcdefghij');
    $reader = app(RepositoryReader::class);

    $connection->executeWithInput('bash -c ' . escapeshellarg(LIVE_READ_SETUP), (string) $shop->deploy_key_public . "\n", sudo: true)->throw();
    $connection->execute('bash -c ' . escapeshellarg(LIVE_READ_PLANT), sudo: true)->throw();

    try {
        $before = liveReadLeftovers($connection);
        $read = $reader->read($server, RepositoryAccess::deployKey($shop), 'main', '/');
        $afterRead = liveReadLeftovers($connection);
        $refused = $reader->read($server, RepositoryAccess::deployKey($stranger), 'main', '/');
        $afterRefused = liveReadLeftovers($connection);
        $folder = array_filter(explode("\n", $connection->execute('ls -1 ' . DeployKeyManager::KEY_DIR, sudo: true)->output));
    } finally {
        $connection->execute('bash -c ' . escapeshellarg(LIVE_READ_TEARDOWN), sudo: true);
    }

    expect($read->failure)->toBeNull()
        ->and($read->facts?->exists('artisan'))->toBeTrue()
        ->and($read->commit)->toMatch('/^[0-9a-f]{40}$/')
        ->and($afterRead)->toBe($before)
        ->and($refused->failure)->toBe("127.0.0.1 refused this app's deploy key. Add the key shown under Source to the repository's deploy keys, then check again.")
        ->and($afterRefused)->toBe($before)
        ->and(array_values(array_intersect(['read-abcdefghij0123456789', 'read-abcdefghij0123456789.git-token'], $folder)))->toBe([])
        ->and(array_values(array_intersect(['read-me', 'read-0123456789abcdefghij', 'read-abcdefghij0123456789.poll'], $folder)))->toBe(['read-me', 'read-0123456789abcdefghij', 'read-abcdefghij0123456789.poll'])
        ->and(collect($folder)->filter(fn(string $name): bool => preg_match('/^read-[a-z0-9]{20}(\.git-token)?$/', $name) === 1)->values()->all())->toBe(['read-0123456789abcdefghij']);
});
