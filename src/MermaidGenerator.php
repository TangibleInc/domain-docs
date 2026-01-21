<?php

declare(strict_types=1);

namespace Tangible\DomainDocs;

/**
 * Generates Mermaid diagram syntax from analyzed domain data.
 */
final class MermaidGenerator
{
    /**
     * Generate an event flow diagram showing which methods emit which events.
     *
     * @param array<array{emitter: string, method: string, event: string}> $event_flows
     */
    public function generate_event_flow_diagram(array $event_flows, string $title = 'Domain Event Flows'): string
    {
        if (empty($event_flows)) {
            return "```mermaid\nflowchart LR\n    NoEvents[No event flows detected]\n```";
        }

        $lines = [
            '```mermaid',
            'flowchart LR',
            "    subgraph title[\"{$title}\"]",
            '    direction LR',
        ];

        // Group events by emitter
        $by_emitter = [];
        foreach ($event_flows as $flow) {
            $by_emitter[$flow['emitter']][] = $flow;
        }

        // Create subgraphs for each emitter
        foreach ($by_emitter as $emitter => $flows) {
            $lines[] = "    subgraph {$emitter}[\"📦 {$emitter}\"]";

            foreach ($flows as $flow) {
                $method_id = $this->sanitize_id("{$emitter}_{$flow['method']}");
                $lines[] = "        {$method_id}[\"{$flow['method']}()\"]";
            }

            $lines[] = '    end';
        }

        // Create event nodes
        $events = array_unique(array_column($event_flows, 'event'));
        $lines[] = '    subgraph Events["📨 Domain Events"]';
        foreach ($events as $event) {
            $event_id = $this->sanitize_id("event_{$event}");
            $lines[] = "        {$event_id}[[\"{$event}\"]]";
        }
        $lines[] = '    end';

        // Create connections
        foreach ($event_flows as $flow) {
            $method_id = $this->sanitize_id("{$flow['emitter']}_{$flow['method']}");
            $event_id = $this->sanitize_id("event_{$flow['event']}");
            $lines[] = "    {$method_id} -->|emits| {$event_id}";
        }

        $lines[] = '    end';
        $lines[] = '```';

        return implode("\n", $lines);
    }

    /**
     * Generate an entity relationship diagram.
     *
     * @param array<string, \ReflectionClass> $entities
     * @param array<array{from: string, to: string, type: string, property: string}> $relationships
     */
    public function generate_er_diagram(array $entities, array $relationships, string $title = 'Entity Relationships'): string
    {
        $lines = [
            '```mermaid',
            'erDiagram',
        ];

        // Define entities with their key properties
        foreach ($entities as $class_name => $reflection) {
            $entity_name = $reflection->getShortName();
            $lines[] = "    {$entity_name} {";

            foreach ($reflection->getProperties() as $property) {
                $type = $property->getType();
                $type_name = 'mixed';

                if ($type instanceof \ReflectionNamedType) {
                    $type_name = $type->getName();
                    // Simplify complex types
                    if (str_contains($type_name, '\\')) {
                        $parts = explode('\\', $type_name);
                        $type_name = end($parts);
                    }
                    if (str_contains($type_name, 'Collection')) {
                        $type_name = 'Collection';
                    }
                }

                $prop_name = $property->getName();

                // Build comment field (PK, nullable indicators)
                $comments = [];
                if ($prop_name === 'id') {
                    $comments[] = 'PK';
                }
                if ($type?->allowsNull()) {
                    $comments[] = 'nullable';
                }
                $comment = !empty($comments) ? '"'.implode(', ', $comments).'"' : '';

                $lines[] = "        {$type_name} {$prop_name} {$comment}";
            }

            $lines[] = '    }';
        }

        // Define relationships
        foreach ($relationships as $rel) {
            $cardinality = match ($rel['type']) {
                'one' => '||--||',
                'zero-or-one' => '||--o|',
                'one-to-many' => '||--o{',
                'many-to-many' => '}o--o{',
                default => '||--||',
            };

            $lines[] = "    {$rel['from']} {$cardinality} {$rel['to']} : \"{$rel['property']}\"";
        }

        $lines[] = '```';

        return implode("\n", $lines);
    }

    /**
     * Generate a state transition diagram.
     *
     * @param array<string, array{entity: string, states: array<string>, transitions: array<array{from: string, to: string, trigger: string}>}> $state_machines
     */
    public function generate_state_diagram(array $state_machines, string $title = 'State Transitions'): string
    {
        if (empty($state_machines)) {
            return "```mermaid\nstateDiagram-v2\n    [*] --> NoStates: No state machines detected\n```";
        }

        $lines = [
            '```mermaid',
            'stateDiagram-v2',
        ];

        foreach ($state_machines as $key => $machine) {
            $entity = $machine['entity'];

            // Create a composite state for each entity's state machine
            $lines[] = "    state \"{$entity}\" as {$entity} {";

            // Add states
            foreach ($machine['states'] as $state) {
                $state_id = $this->sanitize_id("{$entity}_{$state}");
                $display_name = str_replace('_', ' ', $state);
                $display_name = ucwords($display_name);
                $lines[] = "        state \"{$display_name}\" as {$state_id}";
            }

            // Add transitions
            foreach ($machine['transitions'] as $transition) {
                $from_id = $this->sanitize_id("{$entity}_{$transition['from']}");
                $to_id = $this->sanitize_id("{$entity}_{$transition['to']}");
                $lines[] = "        {$from_id} --> {$to_id} : {$transition['trigger']}";
            }

            $lines[] = '    }';
        }

        $lines[] = '```';

        return implode("\n", $lines);
    }

    /**
     * Generate a sequence diagram showing a typical workflow.
     *
     * @param array<array{emitter: string, method: string, event: string}> $event_flows
     */
    public function generate_sequence_diagram(array $event_flows, string $title = 'Domain Event Sequence'): string
    {
        if (empty($event_flows)) {
            return "```mermaid\nsequenceDiagram\n    Note over System: No event flows detected\n```";
        }

        $lines = [
            '```mermaid',
            'sequenceDiagram',
            "    title {$title}",
        ];

        // Get unique participants
        $emitters = array_unique(array_column($event_flows, 'emitter'));
        $lines[] = '    participant EventBus as Event Bus';

        foreach ($emitters as $emitter) {
            $lines[] = "    participant {$emitter}";
        }

        // Add interactions
        foreach ($event_flows as $flow) {
            $lines[] = "    {$flow['emitter']}->>EventBus: {$flow['event']}";
            $lines[] = "    Note right of {$flow['emitter']}: via {$flow['method']}()";
        }

        $lines[] = '```';

        return implode("\n", $lines);
    }

    /**
     * Generate an aggregate boundaries diagram.
     *
     * @param array<string, \ReflectionClass> $entities
     * @param array<string> $aggregates List of aggregate root class names
     * @param array<array{from: string, to: string, type: string, property: string}> $relationships
     */
    public function generate_aggregate_diagram(
        array $entities,
        array $aggregates,
        array $relationships,
        string $title = 'Aggregate Boundaries'
    ): string {
        $lines = [
            '```mermaid',
            'flowchart TB',
            "    subgraph title[\"{$title}\"]",
        ];

        // Group entities by their aggregate
        $aggregate_short_names = [];
        foreach ($aggregates as $agg) {
            $parts = explode('\\', $agg);
            $aggregate_short_names[] = end($parts);
        }

        // Create subgraphs for aggregates
        foreach ($aggregate_short_names as $agg_name) {
            $lines[] = "    subgraph {$agg_name}_agg[\"🔷 {$agg_name} Aggregate\"]";
            $lines[] = "        {$agg_name}[[\"{$agg_name}<br/>(Root)\"]]:::aggregateRoot";

            // Find entities that belong to this aggregate (referenced by it)
            foreach ($relationships as $rel) {
                if ($rel['from'] === $agg_name && !\in_array($rel['to'], $aggregate_short_names, true)) {
                    $lines[] = "        {$rel['to']}[\"{$rel['to']}\"]";
                }
            }

            $lines[] = '    end';
        }

        // Add relationships
        foreach ($relationships as $rel) {
            $from = $rel['from'];
            $to = $rel['to'];
            $arrow = match ($rel['type']) {
                'one-to-many' => '-->',
                'zero-or-one' => '-.->',
                default => '-->',
            };
            $lines[] = "    {$from} {$arrow}|{$rel['property']}| {$to}";
        }

        $lines[] = '    end';
        $lines[] = '    classDef aggregateRoot fill:#e1f5fe,stroke:#01579b,stroke-width:2px';
        $lines[] = '```';

        return implode("\n", $lines);
    }

    /**
     * Sanitize a string to be a valid Mermaid ID.
     */
    private function sanitize_id(string $id): string
    {
        return preg_replace('/[^a-zA-Z0-9_]/', '_', $id) ?? $id;
    }
}
