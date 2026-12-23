<?php

declare(strict_types=1);

use Anthropic\Exceptions\StructuredOutputException;
use Anthropic\Laravel\Facades\Anthropic;
use Anthropic\Laravel\Schema\Schema;
use Anthropic\Resources\Messages;
use Anthropic\Responses\Messages\CreateResponse;
use Anthropic\Schema\Schema as ClientSchema;
use Anthropic\Testing\Blocks;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\AnyOfType;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Tests\TestCase;

uses(TestCase::class);

/**
 * The structured outputs page's contact extraction, as a class.
 */
class StructuredContact
{
    public function __construct(
        public string $name,
        public string $email,
        public string $plan_interest,
        public bool $demo_requested,
    ) {}
}

enum StructuredPlan: string
{
    case Free = 'free';
    case Enterprise = 'Enterprise';
}

enum StructuredRating: int
{
    case One = 1;
    case Two = 2;
}

enum StructuredTier
{
    case Basic;
}

/**
 * A reply holding this JSON text.
 */
function structuredReply(string $json = "{\n  \"name\": \"John Smith\",\n  \"email\": \"john@example.com\",\n  \"plan_interest\": \"Enterprise\",\n  \"demo_requested\": true\n}", string $stopReason = 'end_turn'): CreateResponse
{
    // the structured outputs page's reply, in the default fake's envelope
    return CreateResponse::fake(['content' => [Blocks::text($json)], 'stop_reason' => $stopReason]);
}

/**
 * The page's request, without its format.
 *
 * @return array<string, mixed>
 */
function structuredRequest(): array
{
    return ['model' => 'claude-sonnet-5-5', 'max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => 'Extract the key information from this email: John Smith (john@example.com) is interested in our Enterprise plan and wants to schedule a demo for next Tuesday at 2pm.']]];
}

test('a class gets the format the PHP client gives it', function () {
    expect(Schema::format(StructuredContact::class))->toBe(ClientSchema::format(StructuredContact::class));
});

test('an Illuminate JsonSchema type becomes the format, sanitized', function () {
    $format = Schema::format(JsonSchema::object([
        'name' => JsonSchema::string()->min(1)->max(50)->required(),
        'age' => JsonSchema::integer()->min(0),
    ]));

    // Laravel's serializer puts the type after the properties
    expect($format['schema'])->toEqual([
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'description' => '{minLength: 1, maxLength: 50}'],
            'age' => ['type' => 'integer', 'description' => '{minimum: 0}'],
        ],
        'required' => ['name'],
        'additionalProperties' => false,
    ]);
});

test('an anyOf type is sanitized inside its branches', function () {
    $format = Schema::format(JsonSchema::object([
        'contact' => JsonSchema::anyOf([JsonSchema::string()->max(50), JsonSchema::object(['email' => JsonSchema::string()->format('email')])]),
    ]));

    expect($format['schema']['properties']['contact'])->toEqual(['anyOf' => [
        ['type' => 'string', 'description' => '{maxLength: 50}'],
        ['type' => 'object', 'properties' => ['email' => ['type' => 'string', 'format' => 'email']], 'additionalProperties' => false],
    ]]);
})->skip(! class_exists(AnyOfType::class), 'AnyOfType arrived in Laravel 13');

test('a laravel/ai-style array of property types becomes one object', function () {
    expect(Schema::of(['name' => JsonSchema::string()->required(), 'demo_requested' => JsonSchema::boolean()]))->toEqual([
        'type' => 'object',
        'properties' => ['name' => ['type' => 'string'], 'demo_requested' => ['type' => 'boolean']],
        'required' => ['name'],
    ]);
});

test('validation rules become a schema of what they can say', function () {
    expect(Schema::of([
        'name' => 'required|string|max:255',
        'email' => 'required|email',
        'age' => 'nullable|integer|min:0',
        'plan' => ['required', Rule::in(['free', 'Enterprise'])],
        'tier' => [Rule::enum(StructuredPlan::class)],
        'tags' => 'array|max:5',
        'tags.*' => 'string',
        'address.city' => 'required|string',
        'code' => 'regex:/^[A-Z]+$/',
        'joined' => 'date_format:Y-m-d',
        'site' => 'exists:sites,url',
    ]))->toBe([
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'maxLength' => 255],
            'email' => ['type' => 'string', 'format' => 'email'],
            'age' => ['type' => ['integer', 'null'], 'minimum' => 0],
            'plan' => ['type' => 'string', 'enum' => ['free', 'Enterprise']],
            'tier' => ['type' => 'string', 'enum' => ['free', 'Enterprise']],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5],
            'address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city'], 'additionalProperties' => false],
            'code' => ['type' => 'string', 'pattern' => '^[A-Z]+$'],
            'joined' => ['type' => 'string', 'format' => 'date'],
            'site' => ['type' => 'string'],
        ],
        'required' => ['name', 'email', 'plan', 'address'],
        'additionalProperties' => false,
    ]);
});

test('a schema array of your own goes as it is', function () {
    $schema = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer', 'minimum' => 3]]];

    expect(Schema::format($schema))->toBe(['type' => 'json_schema', 'schema' => $schema]);
});

test('structured() asks for the format and returns the class', function () {
    $fake = Anthropic::fake([structuredReply()]);

    $contact = Anthropic::messages()->structured(structuredRequest(), StructuredContact::class);

    expect($contact)->toBeInstanceOf(StructuredContact::class)
        ->and($contact->email)->toBe('john@example.com')
        ->and($fake->sent(Messages::class)[0]->args()[0]['output_config']['format'])->toBe(Schema::format(StructuredContact::class));
});

test('structured() with rules returns what the validator passed', function () {
    Anthropic::fake([structuredReply()]);

    expect(Anthropic::messages()->structured(structuredRequest(), ['name' => 'required|string', 'email' => 'required|email', 'plan_interest' => 'required|string', 'demo_requested' => 'required|boolean']))
        ->toBe(['name' => 'John Smith', 'email' => 'john@example.com', 'plan_interest' => 'Enterprise', 'demo_requested' => true]);
});

test('a reply that fails is tried once more, with it and what is wrong sent back', function () {
    // composed: the page's reply without a required property, then whole
    $fake = Anthropic::fake([structuredReply('{"name": "John Smith", "email": "john@example.com", "plan_interest": "Enterprise"}'), structuredReply()]);

    $contact = Anthropic::messages()->structured(structuredRequest(), StructuredContact::class);

    $retry = $fake->sent(Messages::class)[1]->args()[0]['messages'];

    expect($contact->demo_requested)->toBeTrue()
        ->and($retry)->toHaveCount(3)
        ->and($retry[1]['role'])->toBe('assistant')
        ->and($retry[1]['content'][0]['text'])->toBe('{"name": "John Smith", "email": "john@example.com", "plan_interest": "Enterprise"}')
        ->and($retry[2]['content'])->toContain('$.demo_requested: is required');
});

test('a rule the schema cannot say still fails the reply, and gets the retry', function () {
    // composed: the page's name and email, then with an email the rule takes
    $fake = Anthropic::fake([structuredReply('{"name": "John Smith", "email": "john@example.com"}'), structuredReply('{"name": "John Smith", "email": "john@acme.example"}')]);

    $contact = Anthropic::messages()->structured(structuredRequest(), ['name' => 'required|string', 'email' => 'required|email|ends_with:@acme.example']);

    expect($contact['email'])->toBe('john@acme.example')
        ->and($fake->sent(Messages::class))->toHaveCount(2);
});

test('a decimal below its bound fails the rules and gets the retry', function () {
    // composed: a price under the rule's minimum, then one above it
    $fake = Anthropic::fake([structuredReply('{"price": "5.00"}'), structuredReply('{"price": "15.00"}')]);

    expect(Anthropic::messages()->structured(structuredRequest(), ['price' => 'required|decimal:2|min:10']))->toBe(['price' => '15.00'])
        ->and($fake->sent(Messages::class))->toHaveCount(2);
});

test('a reply that fails twice throws, and a refusal throws at once', function () {
    $invalid = '{"name": "John Smith", "email": "john@example.com", "plan_interest": "Enterprise"}';
    $fake = Anthropic::fake([structuredReply($invalid), structuredReply($invalid), structuredReply(stopReason: 'refusal')]);

    expect(fn () => Anthropic::messages()->structured(structuredRequest(), StructuredContact::class))->toThrow(StructuredOutputException::class, 'demo_requested')
        ->and(fn () => Anthropic::messages()->structured(structuredRequest(), StructuredContact::class))->toThrow(StructuredOutputException::class, 'refused')
        ->and($fake->sent(Messages::class))->toHaveCount(3);
});

test('a rules array with a field named type or properties is still rules', function () {
    expect(Schema::isRules(['properties' => 'required|array', 'name' => 'required|string']))->toBeTrue()
        ->and(Schema::isRules(['type' => 'string', 'amount' => 'required|numeric']))->toBeTrue()
        ->and(Schema::isRules(['type' => ['required', 'string']]))->toBeTrue()
        ->and(Schema::isRules(['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]))->toBeFalse()
        ->and(Schema::isRules(['properties' => ['name' => ['type' => 'string']]]))->toBeFalse()
        ->and(Schema::isRules(['anyOf' => [['type' => 'string'], ['type' => 'null']]]))->toBeFalse()
        ->and(Schema::of(['type' => 'string', 'amount' => 'required|numeric'])['properties'])->toBe(['type' => ['type' => 'string'], 'amount' => ['type' => 'number']]);
});

test('an in rule lists values of its field type, on each item of an array', function () {
    $properties = Schema::of([
        'rating' => 'required|integer|in:1,2,3',
        'picked' => [Rule::in([1, 2])],
        'stars' => [Rule::enum(StructuredRating::class)],
        'plan' => [Rule::enum(StructuredPlan::class)->only(StructuredPlan::Enterprise)],
        'tags' => 'array|in:billing,sales',
        'label' => ['string', Rule::in([1, 2])],
    ])['properties'];

    expect($properties['rating'])->toBe(['type' => 'integer', 'enum' => [1, 2, 3]])
        ->and($properties['picked'])->toBe(['type' => 'integer', 'enum' => [1, 2]])
        ->and($properties['stars'])->toBe(['type' => 'integer', 'enum' => [1, 2]])
        ->and($properties['plan'])->toBe(['type' => 'string', 'enum' => ['Enterprise']])
        ->and($properties['tags'])->toBe(['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['billing', 'sales']]])
        ->and($properties['label'])->toBe(['type' => 'string', 'enum' => ['1', '2']]);
});

test('nullable lets an enum be null, and required wins over it', function () {
    $properties = Schema::of(['status' => 'nullable|in:draft,sent', 'age' => 'required|nullable|integer'])['properties'];

    expect($properties['status'])->toBe(['type' => ['string', 'null'], 'enum' => ['draft', 'sent', null]])
        ->and($properties['age'])->toBe(['type' => 'integer']);
});

test('a nullable field is asked for in what is sent, and can be missing from a reply', function () {
    $rules = ['seats' => 'nullable|integer', 'status' => 'nullable|in:draft,sent', 'note' => 'sometimes|nullable|string', 'site' => 'nullable|filled|url', 'gone' => 'nullable|missing_if:seats,1', 'size' => 'integer'];
    $fake = Anthropic::fake([structuredReply('{"seats": null}')]);

    expect(Anthropic::messages()->structured(structuredRequest(), $rules))->toBe(['seats' => null]);

    $sent = $fake->sent(Messages::class)[0]->args()[0]['output_config']['format']['schema'];

    // null is a value of the field's for these two alone: `filled` and `missing_if` fail one, and `sometimes` says it can be left out
    expect($sent['required'])->toBe(['seats', 'status'])
        ->and($sent['properties']['seats'])->toBe(['type' => ['integer', 'null']])
        // the API refuses an enum beside a list of types
        ->and($sent['properties']['status'])->toBe(['enum' => ['draft', 'sent', null]])
        ->and(Schema::of($rules)['required'])->toBe([]);
});

test('a tool with rules takes a call without its nullable fields', function () {
    $tool = Anthropic::tool(fn (array $input): string => 'done', name: 'save_note', options: ['input_schema' => ['note' => 'required|string', 'units' => 'nullable|string']]);

    expect($tool->toArray()['input_schema']['required'])->toBe(['note'])
        ->and($tool->call(['note' => 'x']))->toBe('done');
});

test('a nullable enum of the schema builder takes null', function () {
    $schema = ['plan' => JsonSchema::string()->enum(['free', 'paid'])->nullable()->required(), 'items' => JsonSchema::array()->items(JsonSchema::integer()->enum([1, 2])->nullable())];

    expect(Schema::format($schema)['schema']['properties'])->toBe(['plan' => ['enum' => ['free', 'paid', null]], 'items' => ['items' => ['enum' => [1, 2, null]], 'type' => 'array']])
        ->and(ClientSchema::errors(['plan' => null], Schema::of($schema)))->toBe([]);
});

test('rules with arguments and fluent rules give their type', function () {
    $properties = Schema::of([
        'address' => 'required|array:street,city',
        'count' => 'integer:strict',
        'list' => [Rule::array()],
        'amount' => [Rule::numeric()->min(1)],
    ])['properties'];

    expect($properties['address'])->toBe(['type' => 'object', 'properties' => ['street' => ['type' => 'string'], 'city' => ['type' => 'string']], 'required' => [], 'additionalProperties' => false])
        ->and($properties['count'])->toBe(['type' => 'integer'])
        ->and($properties['list'])->toBe(['type' => 'array'])
        ->and($properties['amount'])->toBe(['type' => 'number', 'minimum' => 1]);
});

test('a regex the API cannot compile stays out of the schema', function () {
    expect(Schema::of(['code' => ['regex:/^(?=.*\d)[A-Z0-9]+$/']])['properties']['code'])->toBe(['type' => 'string'])
        ->and(Schema::of(['word' => ['regex:/\bword\b/']])['properties']['word'])->toBe(['type' => 'string']);
});

test('an escaped dot is part of the key, and an empty rules array throws', function () {
    expect(array_keys(Schema::of(['user\.name' => 'required|string'])['properties']))->toBe(['user.name'])
        ->and(fn () => Schema::of([]))->toThrow(InvalidArgumentException::class);
});

test('structured() keeps the other output_config keys, and takes a type or a schema of your own', function () {
    $fake = Anthropic::fake([structuredReply(), structuredReply()]);
    $schema = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];

    $contact = Anthropic::messages()->structured([...structuredRequest(), 'output_config' => ['effort' => 'low']], JsonSchema::object(['name' => JsonSchema::string()->required()]));

    expect($contact['name'])->toBe('John Smith')
        ->and($fake->sent(Messages::class)[0]->args()[0]['output_config']['effort'])->toBe('low')
        ->and(Anthropic::messages()->structured(structuredRequest(), $schema)['email'])->toBe('john@example.com')
        ->and($fake->sent(Messages::class)[1]->args()[0]['output_config']['format'])->toBe(['type' => 'json_schema', 'schema' => $schema]);
});

test('only a reply that fails the check is tried again, and retries: 0 tries none', function (CreateResponse $reply, string $reason, int $retries) {
    $fake = Anthropic::fake([$reply, structuredReply()]);

    try {
        Anthropic::messages()->structured(structuredRequest(), StructuredContact::class, $retries);
        $this->fail('structured() went through.');
    } catch (StructuredOutputException $e) {
        expect($e->reason)->toBe($reason)
            ->and($fake->sent(Messages::class))->toHaveCount(1);
    }
})->with([
    // composed: the page's reply without a required property
    'retries: 0' => [fn () => structuredReply('{"name": "John Smith", "email": "john@example.com", "plan_interest": "Enterprise"}'), 'invalid', 0],
    'a cut-off reply' => [fn () => structuredReply(stopReason: 'max_tokens'), 'max_tokens', 1],
    // the default fake's text
    'no JSON' => [fn () => CreateResponse::fake(), 'no_json', 1],
    // composed: the page's reply without a required property, beside a call to the docs' get_weather tool
    'a tool call' => [fn () => CreateResponse::fake(['content' => [Blocks::text('{"name": "John Smith"}'), Blocks::toolUse('get_weather', ['location' => 'San Francisco, CA'])], 'stop_reason' => 'tool_use']), 'invalid', 1],
]);

test('a reply that never matched the schema gets the same request again, up to the retries', function () {
    // composed: the page on output that never matches says content can be empty
    $failed = fn (): CreateResponse => CreateResponse::fake(['content' => [], 'stop_reason' => 'schema_enforcement_failed']);
    $fake = Anthropic::fake([$failed(), structuredReply(), $failed(), $failed(), $failed()]);

    $contact = Anthropic::messages()->structured(structuredRequest(), StructuredContact::class);
    $sent = $fake->sent(Messages::class);

    expect($contact->email)->toBe('john@example.com')
        ->and($sent)->toHaveCount(2)
        ->and(json_encode($sent[1]->args()[0]))->toBe(json_encode($sent[0]->args()[0]))
        ->and(fn () => Anthropic::messages()->structured(structuredRequest(), StructuredContact::class))->toThrow(StructuredOutputException::class, 'never matched the schema')
        ->and($fake->sent(Messages::class))->toHaveCount(4)
        ->and(fn () => Anthropic::messages()->structured(structuredRequest(), StructuredContact::class, retries: 0))->toThrow(StructuredOutputException::class, 'never matched the schema')
        ->and($fake->sent(Messages::class))->toHaveCount(5);
});

test('a paused turn goes on in its container, and a schema that then fails gets the same request again', function () {
    // composed: the pause_turn page's flow in the default fake's envelope, with the code execution page's container ID
    $paused = fn (): CreateResponse => CreateResponse::fake(['content' => [Blocks::text('Let me search.')], 'stop_reason' => 'pause_turn', 'container' => ['id' => 'container_011CRrLVTn2mHGgrjvFXRUvj', 'expires_at' => '2025-08-14T20:20:42.574Z']]);
    $fake = Anthropic::fake([$paused(), CreateResponse::fake(['content' => [], 'stop_reason' => 'schema_enforcement_failed']), structuredReply()]);

    expect(Anthropic::messages()->structured(structuredRequest(), StructuredContact::class)->email)->toBe('john@example.com');

    [$first, $second, $third] = array_map(fn ($request): array => $request->args()[0], $fake->sent(Messages::class));

    expect($second['messages'])->toBe([...$first['messages'], ['role' => 'assistant', 'content' => [Blocks::text('Let me search.')]]])
        ->and($second['container'])->toBe('container_011CRrLVTn2mHGgrjvFXRUvj')
        // what the paused reply searched for isn't searched, and billed, again
        ->and(json_encode($third))->toBe(json_encode($second));
});

test('a turn paused with resumption on goes on with its token, or with resumption off when it has none', function () {
    $details = fn (array $resumption): array => ['type' => 'pause_turn', 'resumption' => $resumption];
    // composed: the pause_turn page's flow, with the resumption page's token
    $paused = fn (string $text, array $resumption): CreateResponse => CreateResponse::fake(['content' => [Blocks::text($text)], 'stop_reason' => 'pause_turn', 'stop_details' => $details($resumption)]);
    $fake = Anthropic::fake([$paused('One.', ['type' => 'available', 'token' => 'token-1']), $paused('Two.', ['type' => 'available', 'token' => 'token-2']), $paused('Three.', ['type' => 'unavailable']), CreateResponse::fake(['content' => [Blocks::text('Four.')], 'stop_reason' => 'pause_turn']), structuredReply()]);

    expect(Anthropic::messages()->structured([...structuredRequest(), 'resumption' => ['type' => 'enabled'], 'betas' => ['resumption-2026-10-08']], StructuredContact::class)->email)->toBe('john@example.com');

    [$first, $second, $third, $fourth, $fifth] = array_map(fn ($request): array => $request->args()[0], $fake->sent(Messages::class));

    expect($second['resumption'])->toBe(['type' => 'enabled', 'token' => 'token-1'])
        // the turn's replies on one message
        ->and($third['messages'])->toBe([...$first['messages'], ['role' => 'assistant', 'content' => [Blocks::text('One.'), Blocks::text('Two.')]]])
        ->and($third['resumption']['token'])->toBe('token-2')
        ->and($fourth['resumption'])->toBe(['type' => 'disabled'])
        ->and($fifth['resumption'])->toBe(['type' => 'disabled']);
});

test('a turn the connection stopped resuming throws, and isn\'t resumed by structured() itself', function () {
    config(['anthropic.api_key' => 'sk-ant-test', 'anthropic.max_resumes' => 1, 'anthropic.http.laravel_client' => true]);
    $paused = fn (string $token): array => ['id' => 'msg_01XFDUDYJgAACzvnptvVoYEL', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-6', 'content' => [Blocks::text('Let me search.')], 'stop_reason' => 'pause_turn', 'stop_sequence' => null, 'stop_details' => ['type' => 'pause_turn', 'resumption' => ['type' => 'available', 'token' => $token]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 20]];
    Http::fake(['*' => Http::sequence([Http::response($paused('token-1')), Http::response($paused('token-2'))])]);

    expect(fn () => Anthropic::messages()->structured(structuredRequest(), StructuredContact::class))->toThrow(StructuredOutputException::class, 'paused');
    Http::assertSentCount(2);
});

test('a schema that fails after a correction gets the correction again', function () {
    // composed: the page's reply without a required property, then none, then whole
    $fake = Anthropic::fake([structuredReply('{"name": "John Smith"}'), CreateResponse::fake(['content' => [], 'stop_reason' => 'schema_enforcement_failed']), structuredReply()]);

    expect(Anthropic::messages()->structured(structuredRequest(), StructuredContact::class, retries: 2)->email)->toBe('john@example.com');

    $sent = array_map(fn ($request): string => (string) json_encode($request->args()[0]), $fake->sent(Messages::class));

    expect($sent)->toHaveCount(3)
        ->and($sent[1])->toContain('Answer again, fixing these.')
        ->and($sent[2])->toBe($sent[1]);
});

test('a turn that never stops pausing throws after five', function () {
    $fake = Anthropic::fake(array_map(fn (): CreateResponse => CreateResponse::fake(['content' => [Blocks::text('Let me search.')], 'stop_reason' => 'pause_turn']), range(1, 7)));

    expect(fn () => Anthropic::messages()->structured(structuredRequest(), StructuredContact::class))->toThrow(StructuredOutputException::class, 'paused')
        ->and($fake->sent(Messages::class))->toHaveCount(6);
});

test('with rules, an enum in another case passes as its declared case, and a failure carries the reply text', function () {
    // composed: the page's reply, its plan in another case, then twice with an email the rule rejects
    $fake = Anthropic::fake([
        structuredReply("{\n  \"name\": \"John Smith\",\n  \"plan_interest\": \"enterprise\"\n}"),
        structuredReply('{"name": "John Smith", "email": "john@example.com"}'),
        structuredReply('{"name": "John Smith", "email": "john@example.com"}'),
    ]);

    expect(Anthropic::messages()->structured(structuredRequest(), ['name' => 'required|string', 'plan_interest' => 'required|in:Enterprise,Free']))
        ->toBe(['name' => 'John Smith', 'plan_interest' => 'Enterprise']);

    try {
        Anthropic::messages()->structured(structuredRequest(), ['name' => 'required|string', 'email' => 'required|email|ends_with:@acme.example']);
        $this->fail('structured() went through.');
    } catch (StructuredOutputException $e) {
        expect($e->text)->toBe('{"name": "John Smith", "email": "john@example.com"}')
            ->and($fake->sent(Messages::class))->toHaveCount(3);
    }
});

test('a schema of your own is told by its root, and keyed rules throw', function () {
    expect(Schema::isRules(['$ref' => '#/$defs/Contact', '$defs' => ['Contact' => ['type' => 'object']]]))->toBeFalse()
        ->and(Schema::isRules(['allOf' => [['type' => 'object']]]))->toBeFalse()
        ->and(Schema::isRules(['oneOf' => [['type' => 'object'], ['type' => 'null']]]))->toBeFalse()
        ->and(Schema::isRules(['type' => ['object', 'null'], 'properties' => []]))->toBeFalse()
        ->and(fn () => Schema::of(['type' => 'array', 'items' => ['type' => 'string']]))->toThrow(InvalidArgumentException::class, '[items]')
        ->and(fn () => Schema::of(['coords.0' => 'numeric']))->toThrow(InvalidArgumentException::class, 'by its index')
        ->and(fn () => Schema::of(['plan' => [Rule::enum(StructuredPlan::class)->except([StructuredPlan::Free, StructuredPlan::Enterprise])]]))->toThrow(InvalidArgumentException::class, 'allows no value');
});

test('rules give the schema the validator agrees with', function (array $rules, array $schema) {
    expect(Schema::of($rules)['properties'])->toBe($schema);
})->with([
    'decimal, a string of its places' => [['price' => 'required|numeric|decimal:2'], ['price' => ['type' => 'string', 'pattern' => '^-?\d+\.\d{2}$']]],
    'decimal with a range' => [['price' => 'decimal:0,2'], ['price' => ['type' => 'string', 'pattern' => '^-?\d+(\.\d{1,2})?$']]],
    'decimal with size rules, as the number bounds' => [['price' => 'required|decimal:2|min:10|max:500', 'cost' => 'decimal:0,2|between:1,99.5'], [
        'price' => ['type' => 'string', 'pattern' => '^-?\d+\.\d{2}$', 'minimum' => 10, 'maximum' => 500],
        'cost' => ['type' => 'string', 'pattern' => '^-?\d+(\.\d{1,2})?$', 'minimum' => 1, 'maximum' => 99.5],
    ]],
    'array keys with their item rules' => [['options' => 'required|array:color,size', 'options.*' => 'required|string', 'options.size' => 'in:S,L'], ['options' => [
        'type' => 'object',
        'properties' => ['color' => ['type' => 'string'], 'size' => ['type' => 'string', 'enum' => ['S', 'L']]],
        'required' => [],
        'additionalProperties' => false,
    ]]],
    'in values that read back as written' => [['score' => 'numeric|in:0.5,1,1.5'], ['score' => ['type' => 'number', 'enum' => [0.5, 1, 1.5]]]],
    'in values that do not, as strings' => [['score' => 'numeric|in:0.5,1.0'], ['score' => ['type' => 'string', 'enum' => ['0.5', '1.0']]]],
    'an array in, cast to its items' => [['ids' => 'required|array|in:1,2', 'ids.*' => 'integer'], ['ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'enum' => [1, 2]], 'minItems' => 1]]],
    'a required list, empty for Laravel when it has no item' => [['tags' => 'required|array|min:0', 'more' => 'required|array|min:2', 'rest' => 'array', 'some' => 'filled|array'], ['tags' => ['type' => 'array', 'minItems' => 1], 'more' => ['type' => 'array', 'minItems' => 2], 'rest' => ['type' => 'array'], 'some' => ['type' => 'array', 'minItems' => 1]]],
    'declined beside a rule that types the field or lists its values' => [['a' => 'declined|in:no,off', 'b' => 'declined|integer', 'c' => 'declined|string', 'd' => 'declined|boolean'], [
        'a' => ['type' => 'string', 'enum' => ['no', 'off']],
        'b' => ['type' => 'integer'],
        'c' => ['type' => 'string'],
        'd' => ['type' => 'boolean', 'enum' => [false]],
    ]],
    'filled, which fails a null' => [['site' => 'nullable|filled|url'], ['site' => ['type' => 'string', 'format' => 'uri']]],
    'a boolean in' => [['agreed' => 'boolean|in:1'], ['agreed' => ['type' => 'boolean', 'enum' => [true]]]],
    'accepted' => [['terms' => 'accepted'], ['terms' => ['type' => 'boolean', 'enum' => [true]]]],
    'declined, null or not' => [['ads' => 'nullable|declined'], ['ads' => ['type' => 'boolean', 'enum' => [false]]]],
    'a nullable parent of fields that can be missing or null' => [['address' => 'nullable|array', 'address.city' => 'nullable|string'], ['address' => [
        'type' => ['object', 'null'],
        'properties' => ['city' => ['type' => ['string', 'null']]],
        'required' => [],
        'additionalProperties' => false,
    ]]],
    'a nullable parent of a field that must be present' => [['address' => 'nullable|array', 'address.city' => 'present|nullable|string'], ['address' => [
        'type' => 'object',
        'properties' => ['city' => ['type' => ['string', 'null']]],
        'required' => ['city'],
        'additionalProperties' => false,
    ]]],
    'array keys whose rules would require them' => [['terms' => 'required|array:sms,mail', 'terms.*' => 'accepted'], ['terms' => [
        'type' => 'object',
        'properties' => ['sms' => ['type' => 'boolean', 'enum' => [true]], 'mail' => ['type' => 'boolean', 'enum' => [true]]],
        'required' => [],
        'additionalProperties' => false,
    ]]],
    'a nullable parent of a required field' => [['address' => 'nullable|array', 'address.city' => 'required|string'], ['address' => [
        'type' => 'object',
        'properties' => ['city' => ['type' => 'string']],
        'required' => ['city'],
        'additionalProperties' => false,
    ]]],
    'a pure enum in' => [['tier' => [Rule::in([StructuredTier::Basic])]], ['tier' => ['type' => 'string', 'enum' => ['Basic']]]],
    'a regex with a backreference or a large range' => [['a' => 'regex:/^(a)\g1$/', 'b' => 'regex:/^\d{1,1000}$/'], ['a' => ['type' => 'string'], 'b' => ['type' => 'string']]],
    'enum except' => [['plan' => [Rule::enum(StructuredPlan::class)->except(StructuredPlan::Free)]], ['plan' => ['type' => 'string', 'enum' => ['Enterprise']]]],
    'sizes of an object' => [['address' => 'array|max:2', 'address.city' => 'string'], ['address' => [
        'type' => 'object',
        'properties' => ['city' => ['type' => 'string']],
        'required' => [],
        'additionalProperties' => false,
        'maxProperties' => 2,
    ]]],
    'fluent date and string rules' => [['joined' => [Rule::date()->format('Y-m-d')], 'name' => [Rule::string()]], ['joined' => ['type' => 'string', 'format' => 'date'], 'name' => ['type' => 'string']]],
    'an array in on nullable items' => [['ids' => 'array|in:0.5,1.0', 'ids.*' => 'nullable|numeric'], ['ids' => ['type' => 'array', 'items' => ['type' => ['string', 'null'], 'enum' => ['0.5', '1.0', null]]]]],
    'decimal places the wrong way round' => [['price' => 'decimal:3,1'], ['price' => ['type' => 'string']]],
]);

test('a field Laravel fails when it is missing is required', function () {
    $rules = ['terms' => 'accepted', 'ads' => 'declined', 'note' => 'present|nullable|string', 'more.agreed' => 'accepted', 'size' => 'string'];

    expect(Schema::of($rules)['required'])->toBe(['terms', 'ads', 'note', 'more'])
        ->and(array_keys(Validator::make([], $rules)->errors()->toArray()))->toBe(['terms', 'ads', 'note', 'more.agreed']);
});

test('sometimes keeps a field optional, whatever else would require it', function () {
    $rules = ['name' => 'required|string', 'terms' => 'sometimes|accepted', 'ads' => 'sometimes|declined', 'note' => 'sometimes|present|string', 'plan' => 'sometimes|required|string', 'more.agreed' => 'sometimes|accepted'];
    $fake = Anthropic::fake([structuredReply('{"name": "Ann"}')]);

    expect(Anthropic::messages()->structured(structuredRequest(), $rules))->toBe(['name' => 'Ann'])
        ->and($fake->sent(Messages::class)[0]->args()[0]['output_config']['format']['schema']['required'])->toBe(['name']);
});

test('a nullable field that another field\'s rule looks for is not asked for, since a null counts as there', function () {
    $sent = fn (array $rules): array => Schema::format($rules)['schema']['required'];

    // given the null, Laravel would drop the company's name, or fail the phone
    expect($sent(['company_id' => 'nullable|integer', 'company_name' => 'exclude_with:company_id|string']))->toBe([])
        ->and($sent(['email' => 'nullable|email', 'fax' => 'nullable|string', 'phone' => 'missing_with_all:email, fax|string']))->toBe([])
        ->and($sent(['a.b' => 'nullable|string', 'c' => 'present_with:a.b']))->toBe([])
        // the parent of one, which has no rules of its own, and a name with a dot in it
        ->and($sent(['contact.email' => 'nullable|email', 'summary' => 'exclude_with:contact|string']))->toBe([])
        ->and($sent(['people.*.phone' => 'nullable|string', 'note' => 'missing_with:people|string']))->toBe([])
        ->and($sent(['user\.id' => 'nullable|integer', 'name' => 'missing_with:user\.id|string']))->toBe([])
        ->and($sent(['contact.email' => 'nullable|email', 'contact.phone' => 'nullable|string', 'fax' => 'missing_with:contact.email|string']))->toBe(['contact'])
        // `required_with` reads a null as missing
        ->and($sent(['email' => 'nullable|email', 'name' => 'required_with:email|string']))->toBe(['email']);
});

test('a nullable field inside one without rules is asked for with it', function () {
    $sent = Schema::format(['contact.email' => 'nullable|email', 'people.*.phone' => 'nullable|string', 'address' => 'array', 'address.city' => 'nullable|string', 'site.url' => 'sometimes|nullable|url'])['schema'];

    expect($sent['required'])->toBe(['contact', 'people'])
        ->and($sent['properties']['contact']['required'])->toBe(['email'])
        ->and($sent['properties']['people']['items']['required'])->toBe(['phone']);
});

test('an in rule no value of its field type can meet throws', function () {
    expect(fn () => Schema::of(['agreed' => 'boolean|in:yes']))->toThrow(InvalidArgumentException::class, 'allows no value of its field');
});

test('a reply in the shape those schemas ask for passes the rules at the first call', function (array $rules, string $json) {
    $fake = Anthropic::fake([structuredReply($json)]);

    Anthropic::messages()->structured(structuredRequest(), $rules);

    expect($fake->sent(Messages::class))->toHaveCount(1);
})->with([
    // composed: a value of the shape each schema above asks for
    'decimal' => [['price' => 'required|numeric|decimal:2'], '{"price": "20.00"}'],
    'decimal with a bound' => [['price' => 'required|decimal:2|min:10'], '{"price": "15.00"}'],
    'array keys' => [['options' => 'required|array:color,size', 'options.*' => 'string'], '{"options": {"color": "red", "size": "L"}}'],
    'in values as strings' => [['score' => 'required|numeric|in:0.5,1.0'], '{"score": "1.0"}'],
    'an array in' => [['ids' => 'required|array|in:1,2', 'ids.*' => 'integer'], '{"ids": [1, 2]}'],
    'a boolean in' => [['agreed' => 'required|boolean|in:1'], '{"agreed": true}'],
]);
