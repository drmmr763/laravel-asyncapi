<?php

namespace Drmmr763\AsyncApi\Tests\Fixtures\SharedChannel;

use AsyncApi\Attributes\Channel;
use AsyncApi\Attributes\Message;
use AsyncApi\Attributes\Schema;

/**
 * One of two events broadcast on the same group channel.
 */
#[Channel(address: 'staff', description: 'A group channel shared by several events.')]
#[Message(
    name: 'SecondSharedChannelEvent',
    payload: new Schema(type: 'object', properties: ['id' => new Schema(type: 'integer')])
)]
class SecondSharedChannelEvent {}
