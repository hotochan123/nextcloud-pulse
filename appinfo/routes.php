<?php

// SPDX-FileCopyrightText: 2026 hotochan123
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

return [
    'routes' => [
        // ── Moderator SPA (login required) ──────────────────────────────────
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
        // map history-mode deep links of the moderator SPA to the same entry point
        ['name' => 'page#index', 'url' => '/room/{code}', 'verb' => 'GET',
            'requirements' => ['code' => '[A-Za-z0-9]{6}'], 'postfix' => 'room'],

        // ── Moderator API (login required) ──────────────────────────────────
        ['name' => 'roomApi#index',      'url' => '/api/1.0/rooms',                       'verb' => 'GET'],
        ['name' => 'roomApi#create',     'url' => '/api/1.0/rooms',                       'verb' => 'POST'],
        ['name' => 'roomApi#summary',    'url' => '/api/1.0/rooms/{code}/summary',        'verb' => 'GET', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#summaryOverview', 'url' => '/api/1.0/rooms/{code}/summary/overview', 'verb' => 'GET', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#leaderboard', 'url' => '/api/1.0/rooms/{code}/leaderboard',   'verb' => 'GET', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#exportCsv',  'url' => '/api/1.0/rooms/{code}/export',         'verb' => 'GET', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Save the results CSV into the moderator's Files (folder "Pulse")
        ['name' => 'roomApi#saveCsvToFiles', 'url' => '/api/1.0/rooms/{code}/export/files', 'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Deck file (.pulse): export of the deck, preview and import (DeckFileController)
        ['name' => 'deckFile#export',      'url' => '/api/1.0/rooms/{code}/deck',        'verb' => 'GET',  'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'deckFile#saveToFiles', 'url' => '/api/1.0/rooms/{code}/deck/files',  'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'deckFile#importInto',  'url' => '/api/1.0/rooms/{code}/import',      'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'deckFile#preview',     'url' => '/api/1.0/import/preview',           'verb' => 'POST'],
        ['name' => 'deckFile#importRoom',  'url' => '/api/1.0/import',                   'verb' => 'POST'],
        ['name' => 'deckFile#template',    'url' => '/api/1.0/import/template.{format}', 'verb' => 'GET',  'requirements' => ['format' => 'csv|xlsx']],
        ['name' => 'deckFile#exportShared',      'url' => '/api/1.0/shared/{id}/deck',       'verb' => 'GET',  'requirements' => ['id' => '\d+']],
        ['name' => 'deckFile#saveSharedToFiles', 'url' => '/api/1.0/shared/{id}/deck/files', 'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'deckFile#importShared',      'url' => '/api/1.0/shared/{id}/import',     'verb' => 'POST', 'requirements' => ['id' => '\d+']],
        ['name' => 'roomApi#show',       'url' => '/api/1.0/rooms/{code}',                'verb' => 'GET',    'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#destroy',    'url' => '/api/1.0/rooms/{code}',                'verb' => 'DELETE', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#rename',     'url' => '/api/1.0/rooms/{code}/title',          'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#duplicate',  'url' => '/api/1.0/rooms/{code}/duplicate',      'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Empty the room (votes+participants+leaderboard), switch the practice run on/off
        ['name' => 'roomApi#resetRoom',  'url' => '/api/1.0/rooms/{code}/reset',          'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#practice',   'url' => '/api/1.0/rooms/{code}/practice',       'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Quiz: toggle reveal-at-the-end, end the quiz (reveal the last question)
        ['name' => 'roomApi#reveal',     'url' => '/api/1.0/rooms/{code}/reveal',         'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#endQuiz',    'url' => '/api/1.0/rooms/{code}/end',            'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Deck: append a question, set the cursor, delete a question
        ['name' => 'roomApi#addPoll',    'url' => '/api/1.0/rooms/{code}/polls',          'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#reorder',    'url' => '/api/1.0/rooms/{code}/deck/order',     'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#setCurrent', 'url' => '/api/1.0/rooms/{code}/current',        'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#updatePoll', 'url' => '/api/1.0/rooms/{code}/polls/{pollId}',         'verb' => 'PUT',    'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#deletePoll', 'url' => '/api/1.0/rooms/{code}/polls/{pollId}',         'verb' => 'DELETE', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#results',    'url' => '/api/1.0/rooms/{code}/polls/{pollId}/results', 'verb' => 'GET',  'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#resetPoll',  'url' => '/api/1.0/rooms/{code}/polls/{pollId}/reset',   'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        // Question image: upload, remove, (moderator) preview
        ['name' => 'roomApi#uploadImage','url' => '/api/1.0/rooms/{code}/polls/{pollId}/image', 'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#deleteImage','url' => '/api/1.0/rooms/{code}/polls/{pollId}/image', 'verb' => 'DELETE', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#showImage',  'url' => '/api/1.0/rooms/{code}/polls/{pollId}/image', 'verb' => 'GET',    'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#gradeAnswer','url' => '/api/1.0/rooms/{code}/polls/{pollId}/grade',   'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#lockPoll',  'url' => '/api/1.0/rooms/{code}/polls/{pollId}/lock',   'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#unlockPoll','url' => '/api/1.0/rooms/{code}/polls/{pollId}/unlock', 'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        // Filter before the projector: hide/show an answer, the room's switch "AI help"
        ['name' => 'roomApi#moderateAnswer', 'url' => '/api/1.0/rooms/{code}/polls/{pollId}/moderate', 'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#aiHelp',     'url' => '/api/1.0/rooms/{code}/ai-help',        'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Switch "Generated nicknames" of a quiz room
        ['name' => 'roomApi#nicknames',  'url' => '/api/1.0/rooms/{code}/nicknames',      'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#groupAnswers', 'url' => '/api/1.0/rooms/{code}/polls/{pollId}/group', 'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'roomApi#gradeSuggestion', 'url' => '/api/1.0/rooms/{code}/polls/{pollId}/grade-ai', 'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        // Demo/test mode: fill the active question with synthetic votes / empty it again
        ['name' => 'roomApi#demoSeed',  'url' => '/api/1.0/rooms/{code}/demo', 'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#demoClear', 'url' => '/api/1.0/rooms/{code}/demo', 'verb' => 'DELETE', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // AI quiz draft in the composer: is a provider set up, start a draft, read it, cancel it
        ['name' => 'aiDraft#available', 'url' => '/api/1.0/ai', 'verb' => 'GET'],
        // the account confirms the AI notice (once, before its first AI use)
        ['name' => 'aiDraft#notice', 'url' => '/api/1.0/ai/notice', 'verb' => 'POST'],
        // admin section "Pulse": allow AI, daily limit (admins only)
        ['name' => 'admin#saveAi', 'url' => '/api/1.0/admin/ai', 'verb' => 'POST'],
        ['name' => 'aiDraft#start',  'url' => '/api/1.0/rooms/{code}/ai/draft',        'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'aiDraft#status', 'url' => '/api/1.0/rooms/{code}/ai/draft/{task}', 'verb' => 'GET',    'requirements' => ['code' => '[A-Za-z0-9]{6}', 'task' => '\d+']],
        ['name' => 'aiDraft#cancel', 'url' => '/api/1.0/rooms/{code}/ai/draft/{task}', 'verb' => 'DELETE', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'task' => '\d+']],
        // AI summary on the results overview: start, read, cancel; save the edited text into Files
        ['name' => 'aiSummary#start',  'url' => '/api/1.0/rooms/{code}/ai/summary',        'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'aiSummary#status', 'url' => '/api/1.0/rooms/{code}/ai/summary/{task}', 'verb' => 'GET',    'requirements' => ['code' => '[A-Za-z0-9]{6}', 'task' => '\d+']],
        ['name' => 'aiSummary#cancel', 'url' => '/api/1.0/rooms/{code}/ai/summary/{task}', 'verb' => 'DELETE', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'task' => '\d+']],
        ['name' => 'aiSummary#save',   'url' => '/api/1.0/rooms/{code}/summary/files',     'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Self-paced quiz: switch the pace, open/close/extend/release the window,
        // lock joining, remove a person
        ['name' => 'roomApi#pace',      'url' => '/api/1.0/rooms/{code}/pace',     'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Progress per person/question (race/homework), polled adaptively with ?v=
        ['name' => 'roomApi#progress',  'url' => '/api/1.0/rooms/{code}/progress', 'verb' => 'GET',  'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Audience questions (Q&A) on the desk: the list, an action on one (release, hide, projector, answered …)
        ['name' => 'roomApi#questions', 'url' => '/api/1.0/rooms/{code}/questions',      'verb' => 'GET',  'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#question',  'url' => '/api/1.0/rooms/{code}/questions/{id}', 'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'id' => '\d+']],
        // Live reactions on the desk: the counts, the switch "Reactions on projector"
        ['name' => 'roomApi#reactions',    'url' => '/api/1.0/rooms/{code}/reactions', 'verb' => 'GET',  'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'roomApi#setReactions', 'url' => '/api/1.0/rooms/{code}/reactions', 'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],

        // Sharing a deck with colleagues: the owner's shares of a room, the search for users and groups
        ['name' => 'shareApi#index',   'url' => '/api/1.0/rooms/{code}/shares',      'verb' => 'GET',    'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'shareApi#create',  'url' => '/api/1.0/rooms/{code}/shares',      'verb' => 'POST',   'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'shareApi#update',  'url' => '/api/1.0/rooms/{code}/shares/{id}', 'verb' => 'PUT',    'requirements' => ['code' => '[A-Za-z0-9]{6}', 'id' => '\d+']],
        ['name' => 'shareApi#destroy', 'url' => '/api/1.0/rooms/{code}/shares/{id}', 'verb' => 'DELETE', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'id' => '\d+']],
        ['name' => 'shareApi#sharees', 'url' => '/api/1.0/sharees',                  'verb' => 'GET'],
        // ... and the colleague's side: decks shared with me (by room id, never by code), copy one, edit its questions
        ['name' => 'shareApi#shared',      'url' => '/api/1.0/shared',                             'verb' => 'GET'],
        ['name' => 'shareApi#show',        'url' => '/api/1.0/shared/{id}',                        'verb' => 'GET',    'requirements' => ['id' => '\d+']],
        ['name' => 'shareApi#copy',        'url' => '/api/1.0/shared/{id}/copy',                   'verb' => 'POST',   'requirements' => ['id' => '\d+']],
        ['name' => 'shareApi#addPoll',     'url' => '/api/1.0/shared/{id}/polls',                  'verb' => 'POST',   'requirements' => ['id' => '\d+']],
        ['name' => 'shareApi#reorder',     'url' => '/api/1.0/shared/{id}/deck/order',             'verb' => 'POST',   'requirements' => ['id' => '\d+']],
        ['name' => 'shareApi#updatePoll',  'url' => '/api/1.0/shared/{id}/polls/{pollId}',         'verb' => 'PUT',    'requirements' => ['id' => '\d+', 'pollId' => '\d+']],
        ['name' => 'shareApi#deletePoll',  'url' => '/api/1.0/shared/{id}/polls/{pollId}',         'verb' => 'DELETE', 'requirements' => ['id' => '\d+', 'pollId' => '\d+']],
        ['name' => 'shareApi#uploadImage', 'url' => '/api/1.0/shared/{id}/polls/{pollId}/image',   'verb' => 'POST',   'requirements' => ['id' => '\d+', 'pollId' => '\d+']],
        ['name' => 'shareApi#deleteImage', 'url' => '/api/1.0/shared/{id}/polls/{pollId}/image',   'verb' => 'DELETE', 'requirements' => ['id' => '\d+', 'pollId' => '\d+']],
        ['name' => 'shareApi#showImage',   'url' => '/api/1.0/shared/{id}/polls/{pollId}/image',   'verb' => 'GET',    'requirements' => ['id' => '\d+', 'pollId' => '\d+']],

        // ── Join page (public): type in the code ────────────────────────────
        ['name' => 'public#join', 'url' => '/join', 'verb' => 'GET'],

        // ── Participant page (public, no account) ───────────────────────────
        // The room code IS the share token, like /s/{token} for share links.
        ['name' => 'public#show', 'url' => '/s/{code}', 'verb' => 'GET', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],

        // ── Projector/audience view (public): big screen for the projection ──
        ['name' => 'public#screen', 'url' => '/screen/{code}', 'verb' => 'GET', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],

        // ── Embed shell for the Office/PowerPoint add-in (public, content add-in) ──
        ['name' => 'public#embed', 'url' => '/embed', 'verb' => 'GET'],

        // ── Office manifest of the add-in, filled with the addresses of THIS instance ──
        // An Office manifest knows no variables; that is why the server generates
        // it instead of shipping it as a template to be patched by hand.
        ['name' => 'addin#manifest', 'url' => '/addin/manifest.xml', 'verb' => 'GET'],

        // ── Participant API (public; #[PublicPage]/#[NoCSRFRequired] on the controller) ──
        ['name' => 'publicVote#state', 'url' => '/s/{code}/state', 'verb' => 'GET',  'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Overall summary for the phone (all questions), only at the push of a button
        ['name' => 'publicVote#summary', 'url' => '/s/{code}/summary', 'verb' => 'GET', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Serve a question's image publicly (only the running/revealed question)
        ['name' => 'publicVote#image', 'url' => '/s/{code}/polls/{pollId}/image', 'verb' => 'GET', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'pollId' => '\d+']],
        ['name' => 'publicVote#join',  'url' => '/s/{code}/join',  'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'publicVote#vote',  'url' => '/s/{code}/vote',  'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Self-paced: fetch the next question (the only place where a clock starts)
        ['name' => 'publicVote#next',  'url' => '/s/{code}/next',  'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        // Audience questions (Q&A): the list of the tab "Questions", send one, upvote one
        ['name' => 'publicVote#questions',  'url' => '/s/{code}/questions',           'verb' => 'GET',  'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'publicVote#ask',        'url' => '/s/{code}/questions',           'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'publicVote#upvote',     'url' => '/s/{code}/questions/{id}/vote', 'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}', 'id' => '\d+']],
        // Live reactions: the phone's own pressed ones, one tap of the phone's bar
        ['name' => 'publicVote#myReactions', 'url' => '/s/{code}/react',              'verb' => 'GET',  'requirements' => ['code' => '[A-Za-z0-9]{6}']],
        ['name' => 'publicVote#react',      'url' => '/s/{code}/react',               'verb' => 'POST', 'requirements' => ['code' => '[A-Za-z0-9]{6}']],
    ],
];
