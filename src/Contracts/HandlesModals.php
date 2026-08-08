<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Laravel\Converse\ModalClosed;
use Laravel\Converse\ModalSubmission;

interface HandlesModals
{
    public function handleModalSubmit(ModalSubmission $submission): void;

    public function handleModalClose(ModalClosed $closed): void;
}
