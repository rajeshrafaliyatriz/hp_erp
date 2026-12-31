'use client'

/**
 * QA-VISUAL harness (scratch clone only, never part of the product): the real Social Media Publishing screen on its own page, with a stand-in for the app shell so the
 * screen gets the same room it gets in the product: a rail on the left (72 px collapsed, 260 px expanded, ?rail=) and 24 px of padding around the content.
 * The API is answered by Playwright fixtures (qav_driver.py), the components are the real ones.
 */
import { Suspense } from 'react'
import { useSearchParams } from 'next/navigation'
import { SocialPostsView } from '@/components/domain/crm/social-posts-view'

function Shell() {
  const params = useSearchParams()
  const rail = Number(params.get('rail') ?? 72)
  return (
    <div className="flex h-screen flex-col overflow-hidden bg-background">
      <div className="flex h-14 shrink-0 items-center border-b border-border bg-background px-4 text-sm text-muted-foreground" aria-hidden="true">shell header stand-in</div>
      <div className="flex min-h-0 flex-1">
        <aside aria-hidden="true" style={{ width: rail }} className="shrink-0 border-r border-border bg-background" />
        <main data-page-context-root id="qav-scroller" className="g2g-page-scroll min-w-0 flex-1 overflow-auto bg-background">
          <div className="@container/content min-h-full w-full p-6">
            <SocialPostsView />
          </div>
        </main>
      </div>
    </div>
  )
}

export default function AgentHarnessPage() {
  return (
    <Suspense fallback={null}>
      <Shell />
    </Suspense>
  )
}
