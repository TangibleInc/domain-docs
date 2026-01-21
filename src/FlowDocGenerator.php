<?php

declare(strict_types=1);

namespace Tangible\DomainDocs;

/**
 * Main entry point for generating domain documentation.
 *
 * Coordinates the DomainAnalyzer and MermaidGenerator to produce
 * comprehensive Mermaid documentation for a domain model.
 */
final class FlowDocGenerator
{
    private DomainAnalyzer $analyzer;
    private MermaidGenerator $mermaid;

    public function __construct(
        ?DomainAnalyzer $analyzer = null,
        ?MermaidGenerator $mermaid = null,
    ) {
        $this->analyzer = $analyzer ?? new DomainAnalyzer();
        $this->mermaid = $mermaid ?? new MermaidGenerator();
    }

    /**
     * Register entity classes to analyze.
     *
     * @param array<string> $entity_classes
     */
    public function add_entities(array $entity_classes): self
    {
        $this->analyzer->add_entities($entity_classes);

        return $this;
    }

    /**
     * Register event classes to track.
     *
     * @param array<string> $event_classes
     */
    public function add_events(array $event_classes): self
    {
        $this->analyzer->add_events($event_classes);

        return $this;
    }

    /**
     * Generate all documentation as a single markdown document.
     */
    public function generate_full_documentation(string $title = 'Domain Model Documentation'): string
    {
        // Ensure analysis is run with all entities and events registered
        $this->analyzer->analyze();
        $sections = [];

        // Header
        $sections[] = "# {$title}";
        $sections[] = '';
        $sections[] = '_Auto-generated documentation from domain model analysis._';
        $sections[] = '';
        $sections[] = '---';
        $sections[] = '';

        // Table of Contents
        $sections[] = '## Table of Contents';
        $sections[] = '';
        $sections[] = '1. [Entity Relationships](#entity-relationships)';
        $sections[] = '2. [Aggregate Boundaries](#aggregate-boundaries)';
        $sections[] = '3. [Event Flows](#event-flows)';
        $sections[] = '4. [Event Sequence](#event-sequence)';
        $sections[] = '5. [State Transitions](#state-transitions)';
        $sections[] = '6. [Event Reference](#event-reference)';
        $sections[] = '';
        $sections[] = '---';
        $sections[] = '';

        // Entity Relationships
        $sections[] = '## Entity Relationships';
        $sections[] = '';
        $sections[] = $this->mermaid->generate_er_diagram(
            $this->analyzer->get_entities(),
            $this->analyzer->get_relationships(),
        );
        $sections[] = '';

        // Aggregate Boundaries
        $aggregates = $this->get_aggregate_classes();
        if (!empty($aggregates)) {
            $sections[] = '## Aggregate Boundaries';
            $sections[] = '';
            $sections[] = $this->mermaid->generate_aggregate_diagram(
                $this->analyzer->get_entities(),
                $aggregates,
                $this->analyzer->get_relationships(),
            );
            $sections[] = '';
        }

        // Event Flows
        $event_flows = $this->analyzer->get_event_flows();
        $sections[] = '## Event Flows';
        $sections[] = '';
        $sections[] = 'This diagram shows which entity methods emit which domain events.';
        $sections[] = '';
        $sections[] = $this->mermaid->generate_event_flow_diagram($event_flows);
        $sections[] = '';

        // Event Sequence
        $sections[] = '## Event Sequence';
        $sections[] = '';
        $sections[] = 'Sequence diagram showing the flow of events through the system.';
        $sections[] = '';
        $sections[] = $this->mermaid->generate_sequence_diagram($event_flows);
        $sections[] = '';

        // State Transitions
        $state_machines = $this->analyzer->get_state_machines();
        if (!empty($state_machines)) {
            $sections[] = '## State Transitions';
            $sections[] = '';
            $sections[] = $this->mermaid->generate_state_diagram($state_machines);
            $sections[] = '';
        }

        // Event Reference
        $sections[] = '## Event Reference';
        $sections[] = '';
        $sections[] = $this->generate_event_reference();
        $sections[] = '';

        return implode("\n", $sections);
    }

    /**
     * Generate only the event flow diagram.
     */
    public function generate_event_flow(): string
    {
        $this->analyzer->analyze();

        return $this->mermaid->generate_event_flow_diagram(
            $this->analyzer->get_event_flows(),
        );
    }

    /**
     * Generate only the ER diagram.
     */
    public function generate_er_diagram(): string
    {
        $this->analyzer->analyze();

        return $this->mermaid->generate_er_diagram(
            $this->analyzer->get_entities(),
            $this->analyzer->get_relationships(),
        );
    }

    /**
     * Generate only the state diagram.
     */
    public function generate_state_diagram(): string
    {
        $this->analyzer->analyze();

        return $this->mermaid->generate_state_diagram(
            $this->analyzer->get_state_machines(),
        );
    }

    /**
     * Generate a markdown table of all events and their properties.
     */
    public function generate_event_reference(): string
    {
        $events = $this->analyzer->get_events();
        if (empty($events)) {
            return '_No events registered._';
        }

        $lines = [
            '| Event | Properties | Emitted By |',
            '|-------|------------|------------|',
        ];

        $event_flows = $this->analyzer->get_event_flows();
        $emitters_by_event = [];
        foreach ($event_flows as $flow) {
            $emitters_by_event[$flow['event']][] = "{$flow['emitter']}.{$flow['method']}()";
        }

        foreach ($events as $class_name => $reflection) {
            $event_name = $reflection->getShortName();

            // Get constructor parameters as properties
            $constructor = $reflection->getConstructor();
            $properties = [];
            if ($constructor !== null) {
                foreach ($constructor->getParameters() as $param) {
                    $type = $param->getType();
                    $type_name = $type instanceof \ReflectionNamedType ? $type->getName() : 'mixed';
                    $nullable = $type?->allowsNull() ? '?' : '';
                    $properties[] = "`{$nullable}{$type_name} \${$param->getName()}`";
                }
            }

            $properties_str = empty($properties) ? '-' : implode(', ', $properties);
            $emitters_str = isset($emitters_by_event[$event_name])
                ? implode(', ', array_unique($emitters_by_event[$event_name]))
                : '_Not traced_';

            $lines[] = "| **{$event_name}** | {$properties_str} | {$emitters_str} |";
        }

        return implode("\n", $lines);
    }

    /**
     * Get analyzer for advanced access.
     */
    public function get_analyzer(): DomainAnalyzer
    {
        return $this->analyzer;
    }

    /**
     * Get list of aggregate root class names.
     *
     * @return array<string>
     */
    private function get_aggregate_classes(): array
    {
        $aggregates = [];
        foreach ($this->analyzer->get_entities() as $class_name => $reflection) {
            if ($this->analyzer->is_aggregate($class_name)) {
                $aggregates[] = $class_name;
            }
        }

        return $aggregates;
    }
}
