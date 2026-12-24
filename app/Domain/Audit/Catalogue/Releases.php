<?php

/**
 * Platform Services > Releases and Version docs: a release of the product was created, edited, scheduled, published, withdrawn, restored or deleted.
 *
 * One event per real change, written by `App\Domain\Releases\ReleaseWriter` inside the transaction that makes the change, under the ORGANISATION OF THE PERSON WHO ACTED (an audit
 * event needs one, and a platform owner may have selected another in the request). The subject is the release as a person knows it ("Release 1.2.0").
 *
 * The event name says which kind of save it was: `updated` is an edit of a draft or an upcoming release (nobody has relied on it yet, so it is an `activity`); `revised` is an edit of a
 * release that is already published, which readers have seen change. A save that changed nothing writes no event.
 *
 * WHAT AN EVENT SAYS, AND WHAT IT NEVER SAYS. The Audit Log of an organisation is read by its administrators and auditors, and a draft is for platform owners, as is the reason a release
 * was withdrawn. So an event carries the version, the move from one status to another, and counts (changes, documents), and nothing a person typed: no title, no summary, no change, no
 * document, no reason. The reason is kept on the release (`withdraw_reason`), where platform owners read it. No sentence below has a place for any of those.
 */
$definition = [
    'module' => 'releases', 'sub_module' => 'Releases', 'tier' => 'business', 'subject' => 'release', 'changes' => false,
];

return [
    'releases.created' => $definition + [
        'label' => 'Release created',
        'summary' => '{actor} created release {with:version|?} ({with:status|draft})',
    ],
    'releases.updated' => [
        'tier' => 'activity', 'label' => 'Release edited',
        'summary' => '{actor} edited release {with:version|?} before it was published ({with:changed|no details})',
    ] + $definition,
    'releases.revised' => $definition + [
        'label' => 'Published release revised',
        'summary' => '{actor} revised the published release {with:version|?} ({with:changed|no details})',
    ],
    'releases.scheduled' => $definition + [
        'label' => 'Release scheduled',
        'summary' => '{actor} scheduled release {with:version|?} for {with:release_date|a date still to be set}',
    ],
    'releases.unscheduled' => $definition + [
        'label' => 'Release moved back to draft',
        'summary' => '{actor} moved release {with:version|?} back to draft',
    ],
    'releases.published' => $definition + [
        'label' => 'Release published',
        'summary' => '{actor} published release {with:version|?}',
    ],
    'releases.withdrawn' => $definition + [
        'label' => 'Release withdrawn',
        'summary' => '{actor} withdrew release {with:version|?}',
    ],
    'releases.restored' => $definition + [
        'label' => 'Release restored',
        'summary' => '{actor} restored release {with:version|?}',
    ],
    'releases.deleted' => $definition + [
        'label' => 'Draft release deleted',
        'summary' => '{actor} deleted the draft of release {with:version|?}',
    ],
];
