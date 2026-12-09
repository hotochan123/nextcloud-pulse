<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\Pulse\Controller;

use OCA\Pulse\AppInfo\Application;
use OCA\Pulse\Service\Limits;
use OCP\App\IAppManager;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IUserSession;

class PageController extends Controller {
    public function __construct(
        IRequest $request,
        private IAppManager $appManager,
        private IUserSession $userSession,
        private IInitialState $initialState,
        private Limits $limits,
    ) {
        parent::__construct(Application::APP_ID, $request);
    }

    /**
     * Entry point of the moderator SPA. Any signed-in user may create rooms.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse {
        // "To Knorke board": the desk talks to Knorke's own API in the browser,
        // with the moderator's session; Pulse only says whether Knorke is there
        // for this account.
        $user = $this->userSession->getUser();
        $this->initialState->provideInitialState('knorke', $user !== null && $this->appManager->isEnabledForUser('knorke', $user));
        // The composer counts the question against the instance's limit (the
        // server still rejects an overlong one with a message).
        $this->initialState->provideInitialState('questionMax', $this->limits->get(Limits::QUESTION_LENGTH));
        $response = new TemplateResponse(Application::APP_ID, 'index');
        // The default CSP is enough: the app only talks same-origin (its own API, and Knorke's on the same server).
        $response->setContentSecurityPolicy(new ContentSecurityPolicy());
        return $response;
    }
}
