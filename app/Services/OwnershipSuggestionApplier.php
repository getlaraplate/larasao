<?php

declare(strict_types=1);

namespace Laraplate\SAO\Services;

use Laraplate\Core\Models\User;
use Laraplate\SAO\Exceptions\OwnershipSuggestionNotApplicableException;
use Laraplate\SAO\Models\OwnershipSuggestion;
use Laraplate\SAO\Models\Ticket;

/**
 * Applies an ownership suggestion by assigning its suggested owner to the
 * ticket. This is the sanctioned **manual** accept — suggestions are never
 * applied automatically (D14), so a human acts through this one path. A
 * suggestion without a resolvable user or ticket is not applicable and is
 * rejected rather than silently ignored.
 */
final readonly class OwnershipSuggestionApplier
{
    public function apply(OwnershipSuggestion $suggestion): Ticket
    {
        $user = $suggestion->suggestedUser;
        $ticket = $suggestion->ticket;

        if (! $user instanceof User) {
            throw OwnershipSuggestionNotApplicableException::noSuggestedUser($suggestion);
        }

        if (! $ticket instanceof Ticket) {
            throw OwnershipSuggestionNotApplicableException::noTicket($suggestion);
        }

        $ticket->update(['assignee_id' => $user->getKey()]);

        return $ticket;
    }
}
