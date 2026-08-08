<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Http\Request;
use Laravel\Converse\Action;
use Laravel\Converse\Command;
use Laravel\Converse\ModalClosed;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\ModalResponse;
use Laravel\Converse\ModalSubmission;
use Symfony\Component\HttpFoundation\Response;

interface SupportsModals extends Driver
{
    public function modalTrigger(Request $request): Action|Command|null;

    public function openModal(Action|Command $trigger, Modal $modal): Response;

    public function modalEvent(Request $request): ModalSubmission|ModalClosed|null;

    public function supportsModalValidation(): bool;

    public function respondToModal(ModalSubmission $submission, ?ModalResponse $response = null): Response;
}
