<?php

namespace App\Http\Controllers;

use App\Mailbox;
use App\Workflow;

/**
 * Workflows: of a mailbox (Mailbox Settings » Workflows, for admins and
 * users allowed to manage workflows) and of all mailboxes (Manage »
 * Workflows, admins), drawn in the browser and kept with Workflow/*
 * (App\Jmap\Types\Workflows). Manual workflows are run from a
 * conversation's menu (Workflow/run).
 */
class WorkflowsController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * The list: drawn in the browser (js/app/workflows.js), a mailbox's as a page of its settings.
     */
    public function index($mailbox_id = null)
    {
        return view('app', ['mailbox' => $this->editable($mailbox_id)]);
    }

    public function globalIndex()
    {
        return $this->index(null);
    }

    /**
     * A workflow, or a new one: drawn in the browser (js/app/workflows.js), saved with Workflow/set.
     */
    public function edit($mailbox_id = null, $id = null)
    {
        $mailbox = $this->editable($mailbox_id);
        if ($id) {
            Workflow::where('mailbox_id', $mailbox ? $mailbox->id : null)->findOrFail($id);
        }

        return view('app', ['mailbox' => $mailbox]);
    }

    public function globalEdit($id = null)
    {
        return $this->edit(null, $id);
    }

    /**
     * The mailbox whose workflows the user edits (null: all mailboxes, admins).
     */
    protected function editable($mailbox_id)
    {
        $user = auth()->user();
        if (!$mailbox_id) {
            if (!$user->isAdmin()) {
                abort(403);
            }

            return null;
        }
        $mailbox = Mailbox::findOrFail($mailbox_id);
        if (!Workflow::canEdit($user, $mailbox)) {
            abort(403);
        }

        return $mailbox;
    }
}
