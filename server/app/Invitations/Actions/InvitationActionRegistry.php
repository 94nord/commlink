<?php

namespace App\Invitations\Actions;

use InvalidArgumentException;

/**
 * The actions an invitation can carry, the way ChannelRegistry holds the
 * channels. A new action is added in AppServiceProvider and nowhere else.
 */
class InvitationActionRegistry
{
    /** @var array<string, InvitationAction> */
    private array $actions = [];

    /**
     * @param  list<InvitationAction>  $actions
     */
    public function __construct(array $actions)
    {
        foreach ($actions as $action) {
            $this->actions[$action->key()] = $action;
        }
    }

    public function get(string $key): InvitationAction
    {
        return $this->actions[$key] ?? throw new InvalidArgumentException("No invitation action '{$key}'.");
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->actions);
    }
}
