import { afterEach, describe, expect, it, vi } from 'vitest'
import { createUserMessage, StreamedMessage } from '../src/message'
import { Transcript } from '../src/transcript'
import type { AgUiInterrupt, AgUiMessage } from '../src/types'
import { createUploads } from '../src/upload'

afterEach(() => {
  vi.restoreAllMocks()
})

const twoCalls: AgUiMessage = {
  id: 'assistant-1',
  role: 'assistant',
  content: '',
  toolCalls: [
    { id: 'call-1', type: 'function', function: { name: 'SaveNote', arguments: '{}' } },
    { id: 'call-2', type: 'function', function: { name: 'DeleteNote', arguments: '{}' } },
  ],
}

const pausedOnSecond: AgUiInterrupt = { id: 'call-2', reason: 'approval_required', toolCallId: 'call-2' }

function transcriptOf(messages: AgUiMessage[], interrupts: AgUiInterrupt[] = []): Transcript {
  return new Transcript({ source: () => ({ endpoint: '/chat', threadId: 'conv-1', messages, interrupts }) })
}

function answer(...events: Parameters<StreamedMessage['apply']>[0][]): StreamedMessage['message'] {
  return events.reduce((streamed, event) => streamed.apply(event), new StreamedMessage('assistant-2')).message
}

describe('stopped answers', () => {
  it('drops the answers a failed or stopped run left, keeping the prompts and finished answers', () => {
    const transcript = transcriptOf([])
    const failed = transcript.openTurn()
    const stopped = transcript.openTurn()
    const finished = transcript.openTurn()

    failed.messages = [createUserMessage('user-1', 'First'), answer({ type: 'RUN_ERROR', message: 'Overloaded.' })]
    stopped.messages = [
      createUserMessage('user-2', 'Second'),
      answer({ type: 'RUN_CANCELLED', threadId: 'conv-1', runId: 'run-2' }),
    ]
    finished.messages = [answer({ type: 'RUN_FINISHED', threadId: 'conv-1', runId: 'run-3' })]

    transcript.discardStoppedAnswers()

    expect(transcript.messages().map((message) => [message.role, message.status])).toEqual([
      ['user', 'complete'],
      ['user', 'complete'],
      ['assistant', 'complete'],
    ])
  })
})

describe('a snapshot', () => {
  it('releases the previews of the turns it replaces, keeping the ones still in flight', () => {
    const revoke = vi.spyOn(URL, 'revokeObjectURL')
    const transcript = transcriptOf([])
    const [preview] = createUploads([new File(['1'], 'old.png', { type: 'image/png' })])
    const replaced = transcript.openTurn([preview])
    const kept = transcript.openTurn(createUploads([new File(['2'], 'new.png', { type: 'image/png' })]))

    replaced.messages = [createUserMessage('user-1', 'Old')]
    kept.messages = [createUserMessage('user-2', 'New')]

    transcript.adoptSnapshot([], [kept])

    expect(revoke.mock.calls).toEqual([[preview.part.url]])
    expect(transcript.messages().map((message) => message.id)).toEqual(['user-2'])
  })

  it('leaves the payload’s transcript alone when interrupts close no snapshot', () => {
    const transcript = transcriptOf([twoCalls])

    transcript.closeSnapshot([pausedOnSecond])

    expect(transcript.hasSnapshot()).toBe(false)
    expect(transcript.stored()[0].status).toBe('complete')
  })
})

describe('approvals', () => {
  it('renders a message whose restored approvals are all answered as complete', () => {
    const transcript = transcriptOf([twoCalls], [pausedOnSecond])

    transcript.restoreApprovals('assistant-1', [])

    expect(transcript.messages()[0]).toMatchObject({ status: 'complete', approvals: [] })
  })

  it('marks only the paused call of an answered message as responded', () => {
    const transcript = transcriptOf([twoCalls], [pausedOnSecond])

    transcript.markAnswered('assistant-1')

    expect(transcript.messages()[0].toolCalls.map((call) => call.state)).toEqual(['error', 'approval_responded'])
  })

  it('keeps the approvals the server still has pending when a replayed call resolves', () => {
    const transcript = transcriptOf([twoCalls], [pausedOnSecond])
    const pending = [{ id: 'call-2', tool: 'DeleteNote', arguments: {} }]

    transcript.restoreApprovals('assistant-1', pending)
    transcript.recordResolvedCall({
      type: 'TOOL_CALL_RESULT',
      messageId: 'result-1',
      toolCallId: 'call-1',
      content: 'ok',
    })

    expect(transcript.messages()[0]).toMatchObject({ status: 'awaiting_approval', approvals: pending })
  })
})

describe('replayed results', () => {
  it('settles only the call a replayed result answers', () => {
    const transcript = transcriptOf([twoCalls])

    transcript.recordResolvedCall({
      type: 'TOOL_CALL_RESULT',
      messageId: 'result-1',
      toolCallId: 'call-1',
      content: 'ok',
    })

    expect(transcript.messages()[0].toolCalls.map((call) => [call.state, call.result])).toEqual([
      ['complete', 'ok'],
      ['error', null],
    ])
  })

  it('records a result for a call the transcript does not carry without touching it', () => {
    const transcript = transcriptOf([twoCalls])

    transcript.recordResolvedCall({
      type: 'TOOL_CALL_RESULT',
      messageId: 'result-9',
      toolCallId: 'call-9',
      content: 'ok',
    })

    expect(transcript.messages()[0].toolCalls.map((call) => call.state)).toEqual(['error', 'error'])
  })
})
