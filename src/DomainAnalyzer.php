<?php

declare(strict_types=1);

namespace Tangible\DomainDocs;

/**
 * Analyzes domain classes using reflection to extract:
 * - Entity structures (properties, methods)
 * - Event emissions (which methods emit which events)
 * - Relationships between entities
 * - State transitions
 */
final class DomainAnalyzer
{
    /** @var array<string, \ReflectionClass> */
    private array $entities = [];

    /** @var array<string, \ReflectionClass> */
    private array $events = [];

    /** @var array<string, array{emitter: string, method: string, event: string}> */
    private array $event_flows = [];

    /** @var array<string, array{from: string, to: string, type: string, property: string}> */
    private array $relationships = [];

    /** @var array<string, array{entity: string, states: array<string>, transitions: array<array{from: string, to: string, trigger: string}>}> */
    private array $state_machines = [];

    public function __construct(
        private readonly string $base_event_class = 'TangibleDDD\\Domain\\Events\\DomainEvent',
        private readonly string $base_entity_class = 'TangibleDDD\\Domain\\Shared\\Entity',
        private readonly string $base_aggregate_class = 'TangibleDDD\\Domain\\Shared\\Aggregate',
    ) {
    }

    /**
     * Register an entity class for analysis.
     * Note: Call analyze() after adding all entities and events.
     */
    public function add_entity(string $class_name): self
    {
        if (!class_exists($class_name)) {
            throw new \InvalidArgumentException("Class {$class_name} does not exist");
        }

        $this->entities[$class_name] = new \ReflectionClass($class_name);

        return $this;
    }

    /**
     * Register an event class for analysis.
     */
    public function add_event(string $class_name): self
    {
        if (!class_exists($class_name)) {
            throw new \InvalidArgumentException("Class {$class_name} does not exist");
        }

        $this->events[$class_name] = new \ReflectionClass($class_name);

        return $this;
    }

    /**
     * Register multiple entity classes.
     *
     * @param array<string> $class_names
     */
    public function add_entities(array $class_names): self
    {
        foreach ($class_names as $class_name) {
            $this->add_entity($class_name);
        }

        return $this;
    }

    /**
     * Register multiple event classes.
     *
     * @param array<string> $class_names
     */
    public function add_events(array $class_names): self
    {
        foreach ($class_names as $class_name) {
            $this->add_event($class_name);
        }

        return $this;
    }

    /**
     * Analyze all registered entities and events.
     * Call this after adding all entities and events.
     */
    public function analyze(): self
    {
        // Clear previous analysis
        $this->event_flows = [];
        $this->relationships = [];
        $this->state_machines = [];

        // Analyze each entity
        foreach ($this->entities as $reflection) {
            $this->analyze_entity($reflection);
        }

        return $this;
    }

    /**
     * Analyze an entity class to extract relationships and event emissions.
     */
    private function analyze_entity(\ReflectionClass $reflection): void
    {
        $this->extract_relationships($reflection);
        $this->extract_event_emissions($reflection);
        $this->extract_state_machine($reflection);
    }

    /**
     * Extract relationships from entity properties.
     */
    private function extract_relationships(\ReflectionClass $reflection): void
    {
        $entity_name = $reflection->getShortName();

        foreach ($reflection->getProperties() as $property) {
            $type = $property->getType();
            if ($type === null) {
                continue;
            }

            $type_name = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            if ($type_name === null) {
                continue;
            }

            // Check if this is a relationship to another entity
            if (isset($this->entities[$type_name])) {
                $this->relationships[] = [
                    'from' => $entity_name,
                    'to' => $this->entities[$type_name]->getShortName(),
                    'type' => $type->allowsNull() ? 'zero-or-one' : 'one',
                    'property' => $property->getName(),
                ];
            }

            // Check for Collection types (one-to-many)
            if (str_contains($type_name, 'Collection') || str_contains($type_name, 'ArrayCollection')) {
                // Try to extract the element type from docblock
                $docComment = $property->getDocComment();
                if ($docComment !== false && preg_match('/@var\s+Collection<[^,]+,\s*([^>]+)>/', $docComment, $matches)) {
                    $element_type = trim($matches[1]);
                    $short_name = $this->get_short_class_name($element_type);

                    $this->relationships[] = [
                        'from' => $entity_name,
                        'to' => $short_name,
                        'type' => 'one-to-many',
                        'property' => $property->getName(),
                    ];
                }
            }
        }
    }

    /**
     * Extract event emissions by analyzing method bodies.
     */
    private function extract_event_emissions(\ReflectionClass $reflection): void
    {
        $entity_name = $reflection->getShortName();

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $reflection->getName()) {
                continue; // Skip inherited methods
            }

            $source = $this->get_method_source($method);
            if ($source === null) {
                continue;
            }

            // Look for $this->event(new EventClass(...)) pattern
            foreach ($this->events as $event_class => $event_reflection) {
                $event_short = $event_reflection->getShortName();
                if (str_contains($source, "new {$event_short}(") || str_contains($source, "new \\{$event_class}(")) {
                    $this->event_flows[] = [
                        'emitter' => $entity_name,
                        'method' => $method->getName(),
                        'event' => $event_short,
                    ];
                }
            }
        }
    }

    /**
     * Extract state machine from boolean state properties and their transitions.
     */
    private function extract_state_machine(\ReflectionClass $reflection): void
    {
        $entity_name = $reflection->getShortName();

        // Look for is_* properties that indicate state
        foreach ($reflection->getProperties() as $property) {
            $type = $property->getType();
            if (!$type instanceof \ReflectionNamedType || $type->getName() !== 'bool') {
                continue;
            }

            $property_name = $property->getName();
            if (!str_starts_with($property_name, 'is_')) {
                continue;
            }

            $state_name = substr($property_name, 3); // Remove 'is_' prefix
            $states = [$state_name, "not_{$state_name}"];
            $transitions = [];

            // Look for methods that change this state
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $source = $this->get_method_source($method);
                if ($source === null) {
                    continue;
                }

                // Look for state changes: $this->is_active = true/false
                if (preg_match("/\\\$this->{$property_name}\s*=\s*(true|false)/", $source, $matches)) {
                    $new_value = $matches[1] === 'true';
                    $transitions[] = [
                        'from' => $new_value ? "not_{$state_name}" : $state_name,
                        'to' => $new_value ? $state_name : "not_{$state_name}",
                        'trigger' => $method->getName().'()',
                    ];
                }
            }

            if (!empty($transitions)) {
                $this->state_machines["{$entity_name}:{$property_name}"] = [
                    'entity' => $entity_name,
                    'states' => $states,
                    'transitions' => $transitions,
                ];
            }
        }
    }

    /**
     * Get the source code of a method.
     */
    private function get_method_source(\ReflectionMethod $method): ?string
    {
        $filename = $method->getFileName();
        if ($filename === false) {
            return null;
        }

        $start = $method->getStartLine();
        $end = $method->getEndLine();

        if ($start === false || $end === false) {
            return null;
        }

        $source = file($filename);
        if ($source === false) {
            return null;
        }

        return implode('', \array_slice($source, $start - 1, $end - $start + 1));
    }

    /**
     * Get short class name from fully qualified name.
     */
    private function get_short_class_name(string $class_name): string
    {
        $parts = explode('\\', $class_name);

        return end($parts);
    }

    /**
     * Get analyzed event flows.
     *
     * @return array<array{emitter: string, method: string, event: string}>
     */
    public function get_event_flows(): array
    {
        return $this->event_flows;
    }

    /**
     * Get analyzed relationships.
     *
     * @return array<array{from: string, to: string, type: string, property: string}>
     */
    public function get_relationships(): array
    {
        return $this->relationships;
    }

    /**
     * Get analyzed state machines.
     *
     * @return array<string, array{entity: string, states: array<string>, transitions: array<array{from: string, to: string, trigger: string}>}>
     */
    public function get_state_machines(): array
    {
        return $this->state_machines;
    }

    /**
     * Get all registered entities.
     *
     * @return array<string, \ReflectionClass>
     */
    public function get_entities(): array
    {
        return $this->entities;
    }

    /**
     * Get all registered events.
     *
     * @return array<string, \ReflectionClass>
     */
    public function get_events(): array
    {
        return $this->events;
    }

    /**
     * Check if an entity is an aggregate root.
     */
    public function is_aggregate(string $class_name): bool
    {
        if (!isset($this->entities[$class_name])) {
            return false;
        }

        return $this->entities[$class_name]->isSubclassOf($this->base_aggregate_class);
    }
}
