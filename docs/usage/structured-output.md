---
title: Structured Output
weight: 3
---

Structured output makes Claude answer in JSON that matches a schema. In Laravel, `structured()` does the whole round trip: it asks for the format, checks the reply, and returns it.

```php
use Anthropic\Laravel\Facades\Anthropic;

class Contact
{
    public function __construct(
        public string $name,
        public string $email,
        public string $plan_interest,
        public bool $demo_requested,
    ) {}
}

$contact = Anthropic::messages()->structured([
    'model' => 'claude-sonnet-5-6',
    'max_tokens' => 1024,
    'messages' => [
        ['role' => 'user', 'content' => "Extract the key information from this email: {$email->body}"],
    ],
], Contact::class);

$contact->email; // 'john@example.com'
```

## Schemas from what you already have

`structured()` and `Anthropic\Laravel\Schema\Schema::format()` take any of these:

| Schema | Example |
|--------|---------|
| A class | `Contact::class`, built from its constructor ([what a class can hold](https://mozex.dev/docs/anthropic-php/v1/usage/structured-output#what-a-class-can-hold)) |
| An `Illuminate\JsonSchema` type | `JsonSchema::object(['name' => JsonSchema::string()->max(50)->required()])` |
| A laravel/ai-style array of property types | `['name' => JsonSchema::string()->required()]` |
| Validation rules | `['name' => 'required\|string\|max:255', 'email' => 'required\|email', 'tags.*' => 'string']` |
| A JSON schema array | An object schema, or one with `properties`, `anyOf`, `allOf`, `oneOf` or a `$ref` at its root, sent as it is |

A class, a type and a property array come back as the class or the checked array. With rules, the request carries the JSON schema the rules can say (types, `required`, `present`, `accepted`, `declined`, `nullable`, `in`, `Rule::in()`, `Rule::enum()`, `min`/`max`, `decimal` as a string, formats like `email` and `url`, a simple `regex`, `array:street,city`, and `address.city` or `tags.*` nesting), and the reply is checked against every rule by Laravel's validator. That includes rules no schema can say, such as `exists` or `ends_with`, and you get back `validated()`. An `in` value Claude wrote in another case comes back in the case your rule gives it.

Claude can leave an optional property out even when your input has its value. So the request asks for every `nullable` field, with `null` for the ones Claude has nothing for, and `validated()` then holds those as `null`. A field without `required` or `nullable` can still go missing without an error. A nullable parameter of a class works the same way ([more on that](https://mozex.dev/docs/anthropic-php/v1/usage/structured-output#what-a-class-can-hold)); `sometimes|nullable` leaves a field optional, and so does another field's `exclude_with`, `missing_with` or `present_with` naming it, since a `null` counts as present there. Claude 5.5 and earlier take 16 nullable fields in a request.

Constraints Claude doesn't take, like a string's `max`, move into the property's description before the request goes out, and the check afterwards still enforces them. A JSON schema array of your own is the exception: it goes as it is, so run it through `Anthropic\Schema\Schema::sanitize()` first if it has any.

## When the reply doesn't fit

A reply that fails the check gets one more try. The reply and the list of what's wrong go back to Claude, so expect a second billed call. `retries:` sets how many more tries it gets, and `0` turns the retry off. On models later than Claude 5.5 the API can end a reply that never matches the schema itself (`schema_enforcement_failed`): `structured()` then sends the same request again, out of the same tries. A turn that Claude paused for a server tool goes on, up to five times, or as far as [`max_resumes`](./resumption.md) allows when you've set it. A reply that still fails, a refusal, a reply cut off at `max_tokens` and one without JSON throw `Anthropic\Exceptions\StructuredOutputException`. A reply that fails the check and also calls one of your tools isn't retried.

```php
use Anthropic\Exceptions\StructuredOutputException;
use Illuminate\Support\Facades\Log;

try {
    $contact = Anthropic::messages()->structured($request, Contact::class);
} catch (StructuredOutputException $e) {
    Log::warning('Contact extraction failed', ['reason' => $e->reason, 'errors' => $e->errors]);
}
```

## Doing it yourself

For a request you build yourself, put the format in `output_config` and parse the response:

```php
use Anthropic\Laravel\Schema\Schema;

$response = Anthropic::messages()->create([...$request, 'output_config' => ['format' => Schema::format(Contact::class)]]);

$contact = $response->parse(Contact::class);
```

A stream has `parse()` too, and `countTokens()` takes the same `output_config`.

---

For the class attributes, the sanitizer and `parse()`'s errors, see the [Structured Output page in the PHP docs](https://mozex.dev/docs/anthropic-php/v1/usage/structured-output) or Anthropic's [structured outputs guide](https://platform.claude.com/docs/en/build-with-claude/structured-outputs).
