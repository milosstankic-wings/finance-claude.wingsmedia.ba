<?php

namespace App\Policies;

use App\Domain\Access\Permissions;
use App\Models\Document;
use App\Models\User;

class DocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permissions::DOCUMENTS_VIEW);
    }

    public function view(User $user, Document $document): bool
    {
        return $user->can(Permissions::DOCUMENTS_VIEW)
            && ($user->organization_id === null || $user->organization_id === $document->organization_id);
    }

    public function create(User $user): bool
    {
        return $user->can(Permissions::DOCUMENTS_UPLOAD);
    }

    public function verify(User $user, Document $document): bool
    {
        return $user->can(Permissions::INVOICES_VERIFY);
    }

    public function download(User $user, Document $document): bool
    {
        return $this->view($user, $document);
    }
}
