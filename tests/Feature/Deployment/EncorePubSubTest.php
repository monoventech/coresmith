<?php

declare(strict_types=1);

use App\Enums\ApplicationType;
use App\Models\Application;
use App\Models\ApplicationMove;
use App\Models\EncoreBroker;
use App\Models\Server;
use App\Services\Deployment\EncoreInfraConfig;
use App\Services\Detection\Blocker;
use App\Services\Runtime\RepositoryFacts;
use App\Services\Runtime\RepositoryProbe;

function encorePubSubFacts(array $files): RepositoryFacts
{
    $lines = [];

    foreach ($files as $file => $body) {
        $package = str_contains($file, '/') ? basename(dirname($file)) : 'main';
        $content = "package {$package}\n\nimport (\n\t\"context\"\n\t\"net/http\"\n\n\tencore \"sdk.encore.dev/v2\"\n\t\"sdk.encore.dev/v2/pubsub\"\n)\n\n{$body}";

        if ($file === 'main.go') {
            $content .= "\nfunc main() {\n\tencore.Run(http.NewServeMux())\n}\n";
        }

        foreach (explode("\n", $content) as $index => $line) {
            if (preg_match('~' . RepositoryProbe::goPattern($content) . '~', $line) === 1) {
                $lines[$file][] = [$index + 1, trim($line)];
            }
        }
    }

    return new RepositoryFacts(
        ['go.mod' => "module users\n\ngo 1.27.4\n\nrequire sdk.encore.dev/v2 v2.0.6\n", 'encore.service.json' => '{"name": "users"}'],
        markers: ['go.sum'],
        complete: true,
        goLines: $lines,
    );
}

function encorePubSubTooling(RepositoryFacts $facts): mixed
{
    return ApplicationType::Go->language()->tooling(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), $facts)['encore']['pubsub'];
}

function encorePubSubBlockers(RepositoryFacts $facts): array
{
    return array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks(new Application(['type' => ApplicationType::Go, 'framework' => 'encore']), 'encore', $facts, 'x86_64'));
}

test("a service's topics and subscriptions are read from its code, through the variables its subscriptions name", function () {
    $facts = encorePubSubFacts([
        'main.go' => "var Signups = pubsub.NewTopic[*SignupEvent](\"signups\", pubsub.TopicConfig{\n\tExactlyOnce: false,\n})\n\nvar _ = pubsub.NewSubscription(Signups, \"send-welcome\", pubsub.SubscriptionConfig[*SignupEvent]{Handler: sendWelcome})\n",
        'events/events.go' => "var (\n\tOrders = pubsub.Named[*OrderEvent](\"orders\")\n)\n\n// var Old = pubsub.NewTopic[*OrderEvent](\"old-orders\", pubsub.TopicConfig{})\n",
        'billing/billing.go' => "var _ = pubsub.NewSubscription(\n\tevents.Orders, \"bill-orders\",\n\tpubsub.SubscriptionConfig[*OrderEvent]{\n\t\tHandler: bill,\n\t},\n)\n",
    ]);

    expect(encorePubSubTooling($facts))->toBe([
        'topics' => ['signups', 'orders'],
        'subscriptions' => [['topic' => 'signups', 'name' => 'send-welcome'], ['topic' => 'orders', 'name' => 'bill-orders']],
    ])->and(encorePubSubBlockers($facts))->toBe([]);
});

test('a service that only publishes has topics and no subscriptions, and one with neither has no Pub/Sub', function () {
    expect(encorePubSubTooling(encorePubSubFacts(['main.go' => "var Signups = pubsub.NewTopic[*SignupEvent](\"signups\", pubsub.TopicConfig{})\n"])))->toBe(['topics' => ['signups'], 'subscriptions' => []])
        ->and(encorePubSubTooling(encorePubSubFacts(['main.go' => "var handler = http.NewServeMux()\n"])))->toBe(['topics' => [], 'subscriptions' => []]);
});

test('a renamed import of the pubsub package is followed', function () {
    $facts = encorePubSubFacts(['main.go' => "var Signups = ps.NewTopic[*SignupEvent](\"signups\", ps.TopicConfig{})\n"]);
    $files = $facts->goLines;
    $files['main.go'] = array_map(fn(array $line): array => [$line[0], str_replace('"sdk.encore.dev/v2/pubsub"', 'ps "sdk.encore.dev/v2/pubsub"', $line[1])], $files['main.go']);

    expect(encorePubSubTooling(new RepositoryFacts($facts->files, markers: ['go.sum'], complete: true, goLines: $files)))->toBe(['topics' => ['signups'], 'subscriptions' => []]);
});

test('Pub/Sub that Coresmith cannot run is refused, saying what to change', function (string $body, string $problem, string $fix) {
    expect(encorePubSubBlockers(encorePubSubFacts(['main.go' => $body])))->toBe([['field' => 'framework', 'reason' => $problem, 'fix' => $fix]]);
})->with([
    'an ordered topic' => [
        "var Ledger = pubsub.NewOrderedTopic[*Entry](\"ledger\", pubsub.TopicConfig{})\n",
        "main.go line 11 declares the ordered topic ledger, and Coresmith can't keep a topic's messages in order yet.",
        "Declare it with pubsub.NewTopic if the order doesn't matter, or deploy this service with Encore.",
    ],
    'a reference to an ordered topic' => [
        "var Ledger = pubsub.NamedOrdered[*Entry](\"ledger\")\n",
        "main.go line 11 uses the ordered topic ledger, and Coresmith can't keep a topic's messages in order yet.",
        'Reference it with pubsub.Named once its declaration uses pubsub.NewTopic, or deploy this service with Encore.',
    ],
    'a subscription to a function call' => [
        "var _ = pubsub.NewSubscription(shared.Topic(), \"audit\", pubsub.SubscriptionConfig[*Entry]{Handler: audit})\n",
        "main.go line 11 subscribes audit to shared.Topic(), and Coresmith couldn't tell which topic that is.",
        'Subscribe to a topic variable from this service, or reference the topic here with pubsub.Named, like var Signups = pubsub.Named[*SignupEvent]("signups").',
    ],
    'a subscription to a variable the service never declares' => [
        "var _ = pubsub.NewSubscription(Missing, \"lost\", pubsub.SubscriptionConfig[*Entry]{Handler: lost})\n",
        "main.go line 11 subscribes lost to Missing, and Coresmith couldn't tell which topic that is.",
        'Subscribe to a topic variable from this service, or reference the topic here with pubsub.Named, like var Signups = pubsub.Named[*SignupEvent]("signups").',
    ],
    'a topic name on another line' => [
        "var Signups = pubsub.NewTopic[*SignupEvent](\n\t\"signups\",\n\tpubsub.TopicConfig{},\n)\n",
        "main.go line 11 declares a topic, and Coresmith couldn't read its name there.",
        'Write the name as a string on that line, like pubsub.NewTopic[*SignupEvent]("signups", pubsub.TopicConfig{}).',
    ],
    'a topic reference named by a constant' => [
        "var Signups = pubsub.Named[*SignupEvent](SignupsTopic)\n",
        "main.go line 11 uses a topic, and Coresmith couldn't read its name there.",
        'Write the name as a string on that line, like pubsub.Named[*SignupEvent]("signups").',
    ],
    'a subscription spread over three lines' => [
        "var Signups = pubsub.NewTopic[*SignupEvent](\"signups\", pubsub.TopicConfig{})\n\nvar _ = pubsub.NewSubscription(\n\tSignups,\n\t\"send-welcome\",\n\tpubsub.SubscriptionConfig[*SignupEvent]{Handler: sendWelcome},\n)\n",
        "main.go line 13 declares a subscription, and Coresmith couldn't read its topic and name there.",
        'Write the topic and the name together on that line or the next, like pubsub.NewSubscription(Signups, "send-welcome", ...).',
    ],
    'a topic name Encore refuses' => [
        "var Signups = pubsub.NewTopic[*SignupEvent](\"New_Signups\", pubsub.TopicConfig{})\n",
        "The topic New_Signups has a name Encore doesn't accept.",
        'Use at most 63 lowercase letters, digits and dashes, starting with a letter and ending with a letter or digit, like new-signups.',
    ],
    'a topic name too long for Encore' => [
        'var Signups = pubsub.NewTopic[*SignupEvent]("' . str_repeat('signups-', 8) . "x\", pubsub.TopicConfig{})\n",
        'The topic ' . str_repeat('signups-', 8) . "x has a name Encore doesn't accept.",
        'Use at most 63 lowercase letters, digits and dashes, starting with a letter and ending with a letter or digit, like signups.',
    ],
    'a subscription setting Coresmith would ignore' => [
        "var Signups = pubsub.NewTopic[*SignupEvent](\"signups\", pubsub.TopicConfig{})\n\nvar _ = pubsub.NewSubscription(\n\tSignups, \"send-welcome\",\n\tpubsub.SubscriptionConfig[*SignupEvent]{\n\t\tHandler:     sendWelcome,\n\t\tMaxAttempts: 1,\n\t},\n)\n",
        "main.go line 17 sets MaxAttempts on the subscription send-welcome, and Coresmith runs every subscription with Encore's default settings, so it would have no effect.",
        'Remove MaxAttempts, or deploy this service with Encore.',
    ],
    'a filter on the same line' => [
        "var Signups = pubsub.NewTopic[*SignupEvent](\"signups\", pubsub.TopicConfig{})\n\nvar _ = pubsub.NewSubscription(Signups, \"eu-only\", pubsub.SubscriptionConfig[*SignupEvent]{Handler: h, Filter: `attrs.region == \"eu\"`})\n",
        "main.go line 13 sets Filter on the subscription eu-only, and Coresmith runs every subscription with Encore's default settings, so it would have no effect.",
        'Remove Filter, or deploy this service with Encore.',
    ],
    'exactly-once delivery' => [
        "var Signups = pubsub.NewTopic[*SignupEvent](\"signups\", pubsub.TopicConfig{\n\tExactlyOnce: true,\n})\n",
        'main.go line 12 turns on exactly-once delivery for the topic signups, and Coresmith delivers each message at least once.',
        'Remove ExactlyOnce and make the handlers that receive it safe to run twice, or deploy this service with Encore.',
    ],
    'a subscription name Encore refuses' => [
        "var Signups = pubsub.NewTopic[*SignupEvent](\"signups\", pubsub.TopicConfig{})\n\nvar _ = pubsub.NewSubscription(Signups, \"send-welcome-\", pubsub.SubscriptionConfig[*SignupEvent]{Handler: sendWelcome})\n",
        "The subscription send-welcome- has a name Encore doesn't accept.",
        'Use at most 63 lowercase letters, digits and dashes, starting with a letter and ending with a letter or digit, like send-welcome.',
    ],
]);

test("two topics a subscription's variable could mean leave it unresolved", function () {
    $facts = encorePubSubFacts([
        'main.go' => "var _ = pubsub.NewSubscription(events.Orders, \"bill-orders\", pubsub.SubscriptionConfig[*OrderEvent]{Handler: bill})\n",
        'events/events.go' => "var Orders = pubsub.Named[*OrderEvent](\"orders\")\n",
        'legacy/legacy.go' => "var Orders = pubsub.Named[*OrderEvent](\"legacy-orders\")\n",
    ]);

    expect(encorePubSubBlockers($facts)[0]['reason'] ?? null)->toBe("main.go line 11 subscribes bill-orders to events.Orders, and Coresmith couldn't tell which topic that is.");
});

function encorePubSubApp(Server $server, array $pubsub, array $attributes = []): Application
{
    $tooling = ['mains' => ['.' => 'users'], 'web' => '.', 'encore' => ['service' => 'users', 'pubsub' => $pubsub]];

    return Application::factory()->for($server->team)->for($server)->create(['type' => ApplicationType::Go, 'framework' => 'encore', 'slug' => 'users', 'name' => 'users', 'repository_url' => 'https://github.com/acme/shop.git', 'repository_branch' => 'main', 'current_release' => '20261228-090000', 'env_variables' => null, 'stack' => ['language_tooling' => $tooling], ...$attributes]);
}

test("a service's config points its topics at its app's broker on the server, with only its own subscriptions", function () {
    $server = Server::factory()->create();
    $application = encorePubSubApp($server, ['topics' => ['signups', 'orders'], 'subscriptions' => [['topic' => 'signups', 'name' => 'send-welcome']]]);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14152]);

    expect(json_encode(app(EncoreInfraConfig::class)->for($application)['pubsub'] ?? null, JSON_UNESCAPED_SLASHES))->toBe('[{"type":"nsq","hosts":["127.0.0.1:14152"],"topics":{"signups":{"name":"signups","subscriptions":{"send-welcome":{"name":"send-welcome"}}},"orders":{"name":"orders","subscriptions":{}}}}]');
});

test('a service with topics and no broker on its server yet gets no Pub/Sub in its config', function () {
    $server = Server::factory()->create();
    $application = encorePubSubApp($server, ['topics' => ['signups'], 'subscriptions' => []]);
    EncoreBroker::query()->create(['server_id' => Server::factory()->create()->getKey(), 'repository' => 'github.com/acme/shop', 'branch' => 'main', 'port' => 14150]);
    EncoreBroker::query()->create(['server_id' => $server->getKey(), 'repository' => 'github.com/acme/shop', 'branch' => 'staging', 'port' => 14150]);

    expect(app(EncoreInfraConfig::class)->for($application))->toBeArray()->not->toHaveKey('pubsub');
});

test('a service that shares a topic with a service of its app on another server is refused, since their messages would never meet', function () {
    $server = Server::factory()->create(['name' => 'web-1']);
    $other = Server::factory()->for($server->team)->create(['name' => 'web-2']);
    $choice = encorePubSubApp($server, ['topics' => [], 'subscriptions' => []], ['slug' => 'billing', 'name' => 'billing', 'current_release' => null]);
    encorePubSubApp($other, ['topics' => ['signups'], 'subscriptions' => []], ['team_id' => $server->team_id]);
    $facts = encorePubSubFacts(['main.go' => "var Signups = pubsub.Named[*SignupEvent](\"signups\")\n\nvar _ = pubsub.NewSubscription(Signups, \"bill\", pubsub.SubscriptionConfig[*SignupEvent]{Handler: bill})\n"]);
    $blockers = fn(): array => array_map(fn(Blocker $blocker): array => $blocker->toArray(), ApplicationType::Go->language()->checks($choice, 'encore', $facts, 'x86_64'));

    expect($blockers())->toBe([['field' => 'framework', 'reason' => 'users also uses the topic signups and runs on web-2. Each server keeps its own topics, so messages between the two would never arrive.', 'fix' => 'Run both on one server: move users to web-1, or move this app to web-2.']]);

    Application::query()->where('slug', 'users')->update(['repository_branch' => 'staging']);

    expect($blockers())->toBe([]);
});

test("a service moving to another server ahead of the rest of its app isn't refused, and its deploy says messages wait for the others", function () {
    $server = Server::factory()->create(['name' => 'web-1']);
    $other = Server::factory()->for($server->team)->create(['name' => 'web-2']);
    $choice = encorePubSubApp($server, ['topics' => ['signups'], 'subscriptions' => []], ['slug' => 'billing', 'name' => 'billing']);
    encorePubSubApp($other, ['topics' => ['signups'], 'subscriptions' => []], ['team_id' => $server->team_id]);
    ApplicationMove::factory()->create(['application_id' => $choice->id, 'from_server_id' => $other->id, 'to_server_id' => $server->id]);
    $facts = encorePubSubFacts(['main.go' => "var Signups = pubsub.Named[*SignupEvent](\"signups\")\n"]);

    expect(ApplicationType::Go->language()->checks($choice->fresh(), 'encore', $facts, 'x86_64'))->toBe([])
        ->and(ApplicationType::Go->language()->deployNotes($choice->fresh(), $facts))->toContain('encore: users also uses the topic signups and runs on web-2. Until both run on one server, messages between the two are lost.');
});

test("Encore's other gofmt layouts for a subscription are read, and settings that change nothing are allowed", function () {
    $facts = encorePubSubFacts([
        'main.go' => "var Signups = pubsub.NewTopic[*SignupEvent](\"signups\", pubsub.TopicConfig{\n\tTags: map[string]string{\"data\": \"pii\"},\n})\n\nvar _ = pubsub.NewSubscription(\n\tSignups, \"send-welcome\", pubsub.SubscriptionConfig[*SignupEvent]{\n\t\tHandler: sendWelcome,\n\t},\n)\n\nvar _ = pubsub.NewSubscription(\n\tSignups, \"audit\", // keeps a record\n\tpubsub.SubscriptionConfig[*SignupEvent]{Handler: audit},\n)\n\nvar retries = backoff.Config{MaxAttempts: 3, Filter: \"all\"}\n",
    ]);

    expect(encorePubSubTooling($facts))->toBe(['topics' => ['signups'], 'subscriptions' => [['topic' => 'signups', 'name' => 'send-welcome'], ['topic' => 'signups', 'name' => 'audit']]])
        ->and(encorePubSubBlockers($facts))->toBe([]);
});
