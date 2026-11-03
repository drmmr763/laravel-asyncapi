<?php

namespace Drmmr763\AsyncApi;

use AsyncApi\Attributes\AsyncApi as AsyncApiAttribute;
use AsyncApi\Attributes\Channels;
use AsyncApi\Attributes\Components;
use AsyncApi\Attributes\Info;
use AsyncApi\Attributes\Messages;
use AsyncApi\Attributes\Operations;
use AsyncApi\Attributes\Parameters;
use AsyncApi\Attributes\Reference;
use AsyncApi\Attributes\Servers;

class SpecificationBuilder
{
    protected AnnotationScanner $scanner;

    public function __construct(AnnotationScanner $scanner)
    {
        $this->scanner = $scanner;
    }

    /**
     * Build the complete AsyncAPI specification from scanned annotations
     */
    public function build(): array
    {
        $scannedClasses = $this->scanner->scan();

        if (empty($scannedClasses)) {
            throw new \RuntimeException('No AsyncAPI annotations found in the scanned paths.');
        }

        // Find the main AsyncAPI attribute
        $mainSpec = $this->findMainSpecification($scannedClasses);

        if (! $mainSpec) {
            throw new \RuntimeException('No main AsyncAPI attribute found. Please add an #[AsyncApi] attribute to a class.');
        }

        // Build the specification
        $spec = $this->buildSpecification($mainSpec, $scannedClasses);

        return $spec;
    }

    /**
     * Find the main AsyncAPI specification attribute
     */
    protected function findMainSpecification(array $scannedClasses): ?array
    {
        foreach ($scannedClasses as $className => $annotations) {
            foreach ($annotations as $annotation) {
                if ($annotation['type'] === 'AsyncApi') {
                    return [
                        'class' => $className,
                        'attribute' => $annotation['attribute'],
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Build the complete specification array
     */
    protected function buildSpecification(array $mainSpec, array $scannedClasses): array
    {
        /** @var AsyncApiAttribute $asyncApi */
        $asyncApi = $mainSpec['attribute'];

        $spec = [
            'asyncapi' => $asyncApi->asyncapi ?? '3.0.0',
        ];

        // Add info
        if ($asyncApi->info) {
            $spec['info'] = $this->buildInfo($asyncApi->info);
        }

        // Add id
        if ($asyncApi->id) {
            $spec['id'] = $asyncApi->id;
        }

        // Add default content type
        if ($asyncApi->defaultContentType) {
            $spec['defaultContentType'] = $asyncApi->defaultContentType;
        }

        // Add servers
        if ($asyncApi->servers) {
            $spec['servers'] = $this->buildServers($asyncApi->servers);
        }

        // Add channels
        if ($asyncApi->channels) {
            $spec['channels'] = $this->buildChannels($asyncApi->channels);
        }

        // Add operations
        if ($asyncApi->operations) {
            $spec['operations'] = $this->buildOperations($asyncApi->operations);
        }

        // Add components
        if ($asyncApi->components) {
            $spec['components'] = $this->buildComponents($asyncApi->components);
        }

        // Merge standalone #[Channel] / #[Message] annotations declared on
        // individual classes (e.g. Laravel broadcast events) into the spec.
        $this->mergeStandaloneAnnotations($spec, $scannedClasses);

        return $spec;
    }

    /**
     * Merge standalone #[Channel] and #[Message] attributes that are declared
     * directly on scanned classes (rather than on the main #[AsyncApi] root)
     * into the channels and components.messages sections of the spec.
     */
    protected function mergeStandaloneAnnotations(array &$spec, array $scannedClasses): void
    {
        foreach ($scannedClasses as $annotations) {
            $channelAttrs = $this->filterAttributes($annotations, 'Channel');
            $messageAttrs = $this->filterAttributes($annotations, 'Message');

            foreach ($messageAttrs as $message) {
                if (! ($message->name ?? null)) {
                    continue;
                }

                $spec['components']['messages'][$message->name] = $this->attributeToArray($message);
            }

            foreach ($channelAttrs as $channel) {
                if (! ($channel->address ?? null)) {
                    continue;
                }

                $channelSpec = $this->attributeToArray($channel);

                foreach ($messageAttrs as $message) {
                    if (! ($message->name ?? null)) {
                        continue;
                    }

                    $channelSpec['messages'][$message->name] = [
                        '$ref' => '#/components/messages/'.$message->name,
                    ];

                    // Synthesize a receive operation binding the message to the
                    // channel. AsyncAPI 3 tooling (and code generators such as
                    // Modelina) only emit payload models for messages that are
                    // referenced by an operation, so a channel + message pair
                    // is not enough on its own.
                    $spec['operations']['receive'.$message->name] = [
                        'action' => 'receive',
                        'channel' => ['$ref' => '#/channels/'.$channel->address],
                        'messages' => [
                            ['$ref' => '#/channels/'.$channel->address.'/messages/'.$message->name],
                        ],
                    ];
                }

                // Several classes may declare the same channel (a group
                // channel shared by many events). Keep the messages earlier
                // classes put on it rather than replacing the channel, or
                // their operations are left pointing at messages that no
                // longer exist.
                $channelSpec['messages'] = array_merge(
                    $spec['channels'][$channel->address]['messages'] ?? [],
                    $channelSpec['messages'] ?? [],
                );

                $spec['channels'][$channel->address] = $channelSpec;
            }
        }
    }

    /**
     * Pluck the attribute objects of a given annotation type from a scanned
     * class's annotation list.
     */
    protected function filterAttributes(array $annotations, string $type): array
    {
        $attributes = [];

        foreach ($annotations as $annotation) {
            if (($annotation['type'] ?? null) === $type) {
                $attributes[] = $annotation['attribute'];
            }
        }

        return $attributes;
    }

    /**
     * Build the info section
     */
    protected function buildInfo(Info $info): array
    {
        $result = [
            'title' => $info->title,
            'version' => $info->version,
        ];

        if ($info->description) {
            $result['description'] = $info->description;
        }

        if ($info->termsOfService) {
            $result['termsOfService'] = $info->termsOfService;
        }

        if ($info->contact) {
            $result['contact'] = $this->attributeToArray($info->contact);
        }

        if ($info->license) {
            $result['license'] = $this->attributeToArray($info->license);
        }

        if ($info->tags) {
            $result['tags'] = array_map([$this, 'attributeToArray'], $info->tags);
        }

        if ($info->externalDocs) {
            $result['externalDocs'] = $this->attributeToArray($info->externalDocs);
        }

        return $result;
    }

    /**
     * Build the servers section
     */
    protected function buildServers(?Servers $servers): array
    {
        if (! $servers || ! $servers->servers) {
            return [];
        }

        $result = [];
        foreach ($servers->servers as $name => $server) {
            $result[$name] = $this->attributeToArray($server);
        }

        return $result;
    }

    /**
     * Build the channels section
     */
    protected function buildChannels(?Channels $channels): array
    {
        if (! $channels || ! $channels->channels) {
            return [];
        }

        $result = [];
        foreach ($channels->channels as $name => $channel) {
            $result[$name] = $this->attributeToArray($channel);
        }

        return $result;
    }

    /**
     * Build the operations section
     */
    protected function buildOperations(?Operations $operations): array
    {
        if (! $operations || ! $operations->operations) {
            return [];
        }

        $result = [];
        foreach ($operations->operations as $name => $operation) {
            $result[$name] = $this->attributeToArray($operation);
        }

        return $result;
    }

    /**
     * Build the components section
     */
    protected function buildComponents(?Components $components): array
    {
        if (! $components) {
            return [];
        }

        $result = [];

        if ($components->schemas) {
            $result['schemas'] = $this->arrayToSpec($components->schemas);
        }

        if ($components->servers) {
            $result['servers'] = $this->arrayToSpec($components->servers);
        }

        if ($components->channels) {
            $result['channels'] = $this->arrayToSpec($components->channels);
        }

        if ($components->operations) {
            $result['operations'] = $this->arrayToSpec($components->operations);
        }

        if ($components->messages) {
            $result['messages'] = $this->arrayToSpec($components->messages);
        }

        if ($components->securitySchemes) {
            $result['securitySchemes'] = $this->arrayToSpec($components->securitySchemes);
        }

        if ($components->parameters) {
            $result['parameters'] = $this->arrayToSpec($components->parameters);
        }

        if ($components->correlationIds) {
            $result['correlationIds'] = $this->arrayToSpec($components->correlationIds);
        }

        if ($components->replies) {
            $result['replies'] = $this->arrayToSpec($components->replies);
        }

        if ($components->replyAddresses) {
            $result['replyAddresses'] = $this->arrayToSpec($components->replyAddresses);
        }

        if ($components->externalDocs) {
            $result['externalDocs'] = $this->arrayToSpec($components->externalDocs);
        }

        if ($components->tags) {
            $result['tags'] = $this->arrayToSpec($components->tags);
        }

        return $result;
    }

    /**
     * Convert an attribute object to an array
     */
    protected function attributeToArray(object $attribute): array
    {
        // Handle Reference objects specially - use $ref instead of ref
        if ($attribute instanceof Reference) {
            return ['$ref' => $attribute->ref];
        }

        // Handle Messages objects specially - unwrap the messages property
        if ($attribute instanceof Messages) {
            return $this->arrayToSpec($attribute->messages);
        }

        // Handle Parameters objects specially - unwrap the parameters property
        if ($attribute instanceof Parameters) {
            return $this->arrayToSpec($attribute->parameters);
        }

        $result = [];
        $reflection = new \ReflectionObject($attribute);

        foreach ($reflection->getProperties() as $property) {
            $property->setAccessible(true);
            $value = $property->getValue($attribute);

            if ($value === null) {
                continue;
            }

            $name = $property->getName();

            // Handle extension properties - add them with x- prefix
            if ($name === 'x' && is_array($value)) {
                foreach ($value as $key => $extensionValue) {
                    $result['x-'.$key] = $extensionValue;
                }

                continue;
            }

            if (is_object($value)) {
                $result[$name] = $this->attributeToArray($value);
            } elseif (is_array($value)) {
                $result[$name] = $this->arrayToSpec($value);
            } else {
                $result[$name] = $value;
            }
        }

        return $result;
    }

    /**
     * Convert an array to specification format
     */
    protected function arrayToSpec(array $array): array
    {
        $result = [];

        foreach ($array as $key => $value) {
            if (is_object($value)) {
                $result[$key] = $this->attributeToArray($value);
            } elseif (is_array($value)) {
                $result[$key] = $this->arrayToSpec($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
