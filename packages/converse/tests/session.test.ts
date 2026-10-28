import { describe, expect, it, vi } from 'vitest'
import { SessionTracker } from '../src/session'

const unnumbered = { event: null, id: null, data: '{}' }

describe('the session', () => {
  it('moves back to a snapshot’s position', () => {
    const onChange = vi.fn()
    const session = new SessionTracker('conv-1', 20, onChange)

    session.restartAt({ event: null, id: '12', data: '{}' })

    expect(session.current()).toEqual({ threadId: 'conv-1', offset: 12 })
    expect(onChange).toHaveBeenCalledWith({ threadId: 'conv-1', offset: 12 })
  })

  it('stays where it was for a frame that carries no position', () => {
    const onChange = vi.fn()
    const session = new SessionTracker('conv-1', 20, onChange)

    session.advance(unnumbered)
    session.restartAt(unnumbered)
    session.advance(undefined)

    expect(session.current()).toEqual({ threadId: 'conv-1', offset: 20 })
    expect(onChange).not.toHaveBeenCalled()
  })

  it('follows nothing from a snapshot while no thread is followed', () => {
    const onChange = vi.fn()
    const session = new SessionTracker(null, null, onChange)

    session.restartAt({ event: null, id: '12', data: '{}' })

    expect(session.current()).toBeNull()
    expect(onChange).not.toHaveBeenCalled()
  })
})
