<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\User;

class DocumentPolicy
{
    public function view(User $user, Document $document): bool
    {
        return $document->trip->isAccessibleBy($user);
    }

    public function update(User $user, Document $document): bool
    {
        return $document->trip->isEditableBy($user);
    }

    public function delete(User $user, Document $document): bool
    {
        return $this->update($user, $document);
    }
}
