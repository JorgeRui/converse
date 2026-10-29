import { describe, expect, it } from 'vitest'
import { createUploads, uploadsFromParts } from '../src/upload'

describe('uploads', () => {
  it('renders a file the browser could not type with no media type', () => {
    const [upload] = createUploads([new File(['?'], 'notes')])

    expect(upload.part).toEqual({ type: 'file', filename: 'notes', mediaType: null, url: expect.any(String) })
  })

  it('types a stored file that named no media type by what the server answered with', async () => {
    const blob = new Blob(['%PDF'], { type: 'application/pdf' })
    const [upload] = uploadsFromParts(
      [{ type: 'file', filename: 'invoice.pdf', mediaType: null, url: '/files/invoice.pdf' }],
      async () => new Response(blob),
    )

    const file = await upload.file(new AbortController().signal)

    expect(file.name).toBe('invoice.pdf')
    expect(file.type).toBe('application/pdf')
  })

  it('skips a stored file with no URL to fetch it from', () => {
    expect(uploadsFromParts([{ type: 'file', filename: 'gone.pdf', mediaType: null, url: null }])).toEqual([])
  })
})
