<?php

declare(strict_types=1);

namespace Semitexa\Mcp\Domain\Model;

/**
 * One tool as tools/list describes it. The hints tell a client what calling it
 * does, so it can ask the user first: read-only (asks nothing of the project),
 * destructive (changes or removes what is there), idempotent (a second call
 * with the same input changes nothing more).
 */
final readonly class McpTool
{
    /** @param array<string, mixed> $inputSchema a JSON Schema object */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema = ['type' => 'object', 'properties' => []],
        public ?string $title = null,
        public bool $readOnly = false,
        public bool $destructive = false,
        public bool $idempotent = false,
        /** Whether the tool reaches beyond the project (a tool declared with #[AsTool] says so). */
        public bool $openWorld = false,
    ) {
        if (preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $name) !== 1) {
            throw new \InvalidArgumentException("An MCP tool name is 1-64 letters, digits, _, - or .: \"{$name}\".");
        }
    }

    /** @return list<string> */
    public function requiredInputs(): array
    {
        $required = $this->inputSchema['required'] ?? [];

        return is_array($required) ? array_values(array_filter($required, 'is_string')) : [];
    }

    /**
     * Arguments that show the shape of a call: each required input with a value its schema
     * gives (an example, the first allowed value, the default) or one of its type, so an agent
     * told what is missing sees how to send it (idea-mcp-missing-argument-error-shows-example).
     *
     * @return array<array-key, mixed> keyed by input name; PHP makes a name like "0" an int key
     */
    public function exampleArguments(): array
    {
        $properties = is_array($this->inputSchema['properties'] ?? null) ? $this->inputSchema['properties'] : [];
        $example = [];
        foreach ($this->requiredInputs() as $input) {
            $property = is_array($properties[$input] ?? null) ? $properties[$input] : [];
            $example[$input] = self::exampleOf($input, $property);
        }

        return $example;
    }

    /** @param array<array-key, mixed> $property */
    private static function exampleOf(string $input, array $property): mixed
    {
        if (is_array($property['examples'] ?? null) && array_key_exists(0, $property['examples'])) {
            return $property['examples'][0];
        }
        if (is_array($property['enum'] ?? null) && array_key_exists(0, $property['enum'])) {
            return $property['enum'][0];
        }
        if (array_key_exists('default', $property)) {
            return $property['default'];
        }
        $type = $property['type'] ?? 'string';
        $type = is_array($type) ? ($type[0] ?? 'string') : $type;

        return match ($type) {
            'integer' => 1,
            'number' => 1.5,
            'boolean' => true,
            'array' => [],
            'object' => new \stdClass(),
            'null' => null,
            default => '<' . $input . '>',
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $schema = $this->inputSchema;
        if (is_array($schema['properties'] ?? null)) {
            // A JSON object, also when empty or when its only name reads as a number ("0") (review, mcp#16).
            $schema['properties'] = (object) $schema['properties'];
        }

        return array_filter([
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $schema,
            'annotations' => [
                'readOnlyHint' => $this->readOnly,
                'destructiveHint' => $this->destructive,
                'idempotentHint' => $this->idempotent,
                'openWorldHint' => $this->openWorld,
            ],
        ], static fn (mixed $v): bool => $v !== null);
    }
}
