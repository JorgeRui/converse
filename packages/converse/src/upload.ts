import type { ChatConnection, ChatFilePart, ChatFileRequest, ChatMessagePart } from './types'

/**
 * Fetches a file the transcript links to, ready to be read.
 */
type FileFetcher = NonNullable<ChatConnection['fetchFile']>

/**
 * A file part with a URL to fetch or preview it from.
 */
type StoredFilePart = ChatFilePart & { url: string }

/**
 * A file a turn sends, and the part its message renders it as.
 */
export type ChatUpload = {
  part: StoredFilePart
  // A file the browser holds resolves at once, while one rebuilt from the transcript is fetched when the turn is sent.
  file: (signal: AbortSignal) => Promise<File>
}

/**
 * Get the uploads for the files a message is sent with.
 */
export function createUploads(files: readonly File[]): ChatUpload[] {
  return files.map((file) => ({
    part: { type: 'file', filename: file.name, mediaType: file.type || null, url: URL.createObjectURL(file) },
    file: () => Promise.resolve(file),
  }))
}

/**
 * Release the previews this browser made for files it sent.
 */
export function releaseUploads(uploads: ChatUpload[]): void {
  for (const upload of uploads) {
    URL.revokeObjectURL(upload.part.url)
  }
}

/**
 * Get the uploads a rendered message carried, so a turn rebuilt from the transcript sends its files again.
 */
export function uploadsFromParts(parts: ChatMessagePart[], fetcher: FileFetcher = fetchSameOrigin): ChatUpload[] {
  return parts.filter(isStoredFile).map((part) => ({ part, file: fetchOnce(part, fetcher) }))
}

/**
 * Determine if a part is a file with a URL to fetch it from.
 */
function isStoredFile(part: ChatMessagePart): part is StoredFilePart {
  return part.type === 'file' && part.url !== null
}

/**
 * Fetch a file with the session cookie, for a transport that does not fetch files itself.
 */
function fetchSameOrigin({ url, signal }: ChatFileRequest): Promise<Response> {
  return fetch(url, { credentials: 'same-origin', signal })
}

/**
 * Fetch a stored file once, letting a later send try again after a fetch that failed.
 */
function fetchOnce(part: StoredFilePart, fetcher: FileFetcher): ChatUpload['file'] {
  let fetching: Promise<File> | null = null

  return (signal) => {
    if (fetching === null) {
      fetching = fetchFile(part, fetcher, signal)
      fetching.catch(() => {
        fetching = null
      })
    }

    return fetching
  }
}

/**
 * Fetch a stored file from the URL its part renders it from.
 */
async function fetchFile(part: StoredFilePart, fetcher: FileFetcher, signal: AbortSignal): Promise<File> {
  const response = await fetcher({ url: part.url, signal })

  if (!response.ok) {
    throw new Error(`The chat could not fetch "${part.filename}" again.`)
  }

  const blob = await response.blob()

  return new File([blob], part.filename, { type: part.mediaType ?? blob.type })
}
