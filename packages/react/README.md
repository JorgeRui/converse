# Laravel Converse for React

<p align="left">
<a href="https://github.com/laravel/converse/actions/workflows/tests.yml"><img src="https://github.com/laravel/converse/actions/workflows/tests.yml/badge.svg" alt="Build Status"></a>
<a href="https://www.npmjs.com/package/@laravel/converse-react"><img src="https://img.shields.io/npm/dt/@laravel/converse-react" alt="Total Downloads"></a>
<a href="https://www.npmjs.com/package/@laravel/converse-react"><img src="https://img.shields.io/npm/v/@laravel/converse-react" alt="Latest Stable Version"></a>
<a href="https://www.npmjs.com/package/@laravel/converse-react"><img src="https://img.shields.io/npm/l/@laravel/converse-react" alt="License"></a>
</p>

- [Introduction](#introduction)
- [Installation](#installation)
- [Chatting With An Agent](#chatting-with-an-agent)
- [The `<Chat>` Component](#the-chat-component)
- [The `useChat` Hook](#the-usechat-hook)
- [Status](#status)
- [Messages](#messages)
- [Sending](#sending)
- [The Composer](#the-composer)
- [Anchoring The Transcript](#anchoring-the-transcript)
- [The Transport](#the-transport)
- [License](#license)

## Introduction

Easily build chat interfaces for [Laravel AI](https://github.com/laravel/ai) agents in your React application.

> [!WARNING]
> This is an early preview, not a finished package. It is not in its final form: names, props, options, and the shape of the payload will change, and they will change without a deprecation path or a migration guide. Do not build anything on it that you are not prepared to rewrite.

## Installation

```bash
npm install @laravel/converse-react
```

Requires React 19.2 or later.

## Chatting With An Agent

Laravel Converse manages the client-side state for a conversation with a Converse bot. It tracks messages, streamed responses, pending approvals, queued prompts, and errors while you render the interface.

Your Laravel application stores the thread. Each message is sent as a JSON `POST` request that claims a run for the thread, and the thread's AG-UI events, every turn on it included, are read from one stream that every open tab follows and a reloaded page picks back up.

To get started, pass the chat payload returned by your controller to the `<Chat>` component:

```tsx
import { Chat } from "@laravel/converse-react";
import type { ChatPayload } from "@laravel/converse-react";

export default function Thread({ chat }: { chat: ChatPayload }) {
    return (
        <Chat chat={chat}>
            {({ messages, send, status }) => (
                <>
                    {messages.map((message) => (
                        <div key={message.id}>
                            <strong>{message.role}</strong>
                            <p>{message.content}</p>
                        </div>
                    ))}

                    <button
                        disabled={status !== "ready"}
                        onClick={() => send("Hello!")}
                    >
                        Send
                    </button>
                </>
            )}
        </Chat>
    );
}
```

The [Laravel Converse documentation](https://github.com/laravel/converse#web-chat) covers the server side of the web chat, along with rendering the `<Chat>` component, approvals, errors, paging older messages, and starting new conversations. This README is the reference for the package's API.

## The `<Chat>` Component

The `<Chat>` component takes the chat payload and hands you the thread through a render prop. Every option `useChat` accepts except `onSessionChange` is also a prop, so a page rarely needs to reach for the hook just to pass a single callback:

```ts
type ChatProps = {
    chat: ChatSource;

    // Forwarded to `useChat`
    connection?: ChatConnection;
    history?: ChatMessage[];
    queue?: "queue" | "drop" | "interrupt";
    headers?: Record<string, string>;
    csrfToken?: string;
    credentials?: RequestCredentials;
    onEvent?: (event: AgUiEvent) => void;
    onFinish?: (message: ChatMessage) => void;
    onError?: (error: Error) => void;

    // The component's own
    anchorPrompts?: boolean;
    hasPrevious?: boolean;
    loadPrevious?: () => void;
    ref?: Ref<ChatRef>;

    children: (props: ChatRenderProps) => ReactNode;
};
```

Every prop is read fresh: `queue` each time a message arrives while the thread is busy, so it may change at runtime; the transport props (`connection`, `headers`, `csrfToken`, and `credentials`) at the start of every request, so a changed header reaches the next turn; and `history` on every render, falling back to the payload's transcript while it is absent.

```tsx
<Chat chat={chat} onError={report}>
    {({ messages, send, status }) => (
        // ...
    )}
</Chat>
```

The `anchorPrompts` prop scrolls each new prompt to the top of the transcript and holds it there. It defaults to `true`. You may turn it off for a chat in a sidebar, where reserving a viewport of room under the prompt is worse than leaving the scroll alone. The `hasPrevious` and `loadPrevious` props are passed straight through to the render prop, for a page driving pagination itself rather than nesting `<InfiniteScroll>`.

A `ref` reaches the chat from outside the render prop, such as from a timer in an effect, and receives the same values the render prop does:

```tsx
import { Chat, type ChatRef } from "@laravel/converse-react";
import { useRef } from "react";

const thread = useRef<ChatRef>(null);

<Chat ref={thread} chat={chat}>
    {({ messages }) => (
        // ...
    )}
</Chat>

<button onClick={() => thread.current?.reset()}>Start over</button>
```

## The `useChat` Hook

The `<Chat>` component is `useChat` plus the composer and the transcript anchor, already wired together. You may use the hook directly when you want to own that wiring:

```tsx
import { useChat } from "@laravel/converse-react";
import type { ChatPayload } from "@laravel/converse-react";

export default function Thread({ chat }: { chat: ChatPayload }) {
    const { messages, send, status } = useChat(chat);

    // ...
}
```

The hook accepts the payload directly or as a getter. A changed prop updates the transcript on the next render, including after an Inertia partial reload.

The second argument given to `useChat` is an options object:

```ts
type UseChatOptions = {
    connection?: ChatConnection;
    history?: ValueOrGetter<ChatMessage[] | undefined>;
    queue?: "queue" | "drop" | "interrupt";
    headers?: Record<string, string>;
    csrfToken?: string;
    credentials?: RequestCredentials;
    onEvent?: (event: AgUiEvent) => void;
    onFinish?: (message: ChatMessage) => void;
    onError?: (error: Error) => void;
    onSessionChange?: (session: ChatSession | null) => void;
};
```

The `history` option may be a value or a getter. It supplies the transcript when it does not come from the payload, which is read again whenever it is absent.

The `onEvent` callback receives every AG-UI event as it arrives, `onFinish` the completed message, and `onError` anything the transport threw.

The `queue` option is read from the latest render each time a message arrives while the thread is busy, so it may change at runtime. The transport options (`connection`, `headers`, `csrfToken`, and `credentials`) are read from the latest render at the start of every request, so a changed one reaches the next turn.

Each of these except `onSessionChange` is also a prop on `<Chat>`. On the component they are plain values rather than getters, since React re-renders on a prop change anyway.

## Status

The `status` value is one of the following:

| Status      | Meaning                                                      |
| ----------- | ------------------------------------------------------------ |
| `ready`     | Nothing in flight                                            |
| `submitted` | Sent, waiting for the first event                            |
| `streaming` | Events arriving                                              |
| `resuming`  | Rejoined a run already in flight, replaying the events it already wrote |
| `error`     | The last request failed                                      |

A separate `streaming` boolean is also returned. The `can` object exposes what the thread supports: `can.approve`, `can.stream`, and `can.retry`. A handler bot neither pauses for approval nor replays a failed turn, so both are `false` for it.

## Messages

The `content` property is the answer with the streamed fragments already joined, which is all a simple transcript needs:

```tsx
<section>
    {messages.map((message) => (
        <article key={message.id}>
            <p>{message.content}</p>
        </article>
    ))}
</section>
```

The `parts` property is the same answer as an ordered list. You may render it instead when a turn uses tools, reasoning, or search, so each piece appears where it arrived rather than collected at the end:

```tsx
<section>
    {messages.map((message) => (
        <article key={message.id}>
            {message.parts.map((part, index) => {
                switch (part.type) {
                    case "text":
                        return (
                            <div
                                key={index}
                                dangerouslySetInnerHTML={{
                                    __html: renderStreamingMarkdown(part.text),
                                }}
                            />
                        );
                    case "reasoning":
                        return (
                            <details key={index}>
                                <summary>Thinking</summary>
                                <div
                                    dangerouslySetInnerHTML={{
                                        __html: renderStreamingMarkdown(
                                            part.text,
                                        ),
                                    }}
                                />
                            </details>
                        );
                    case "dynamic-tool":
                        return (
                            <div key={index}>
                                {part.toolName}: {part.state}
                                <p>{part.errorText ?? part.output}</p>
                            </div>
                        );
                    case "source-url":
                        return (
                            <a key={index} href={part.url}>
                                {part.title ?? part.url}
                            </a>
                        );
                }
            })}
        </article>
    ))}
</section>
```

A part is added when its content arrives, so a message that is still thinking has none at all. The [Laravel Converse documentation](https://github.com/laravel/converse#rendering-the-chat) covers the `isAwaitingContent` and `renderStreamingMarkdown` helpers. The `reasoning` and `citations` properties remain on the message as flattened conveniences, but they do not express ordering.

Each message also carries its `status`, the `error` of a turn that failed, the `provider` and `model` that answered, its token `usage`, and `createdAt`. Besides the parts above, a part may be a `file` or a `data-*` extension part. A provider's own tools, such as web search, arrive as `data-provider-tool` parts, so you may show the search next to the answer it informed.

Messages sent from the browser are rendered immediately. The send itself answers with the run, not the message: the thread's stream hands the prompt back under its stored ID, naming the local copy as `clientMessageId`, so the local copy is kept rather than rendered twice and takes the stored ID once the run finishes.

## Sending

The [Laravel Converse documentation](https://github.com/laravel/converse#sending-messages-from-the-browser) covers the `send` and `cancel` methods and the `queue` modes. Per-page settings, such as a persona or a model, belong in the server route that renders `Converse::chat`, since a turn carries nothing but the message.

The `queue` mode also covers a message the server refuses because another tab's run holds the thread: the chat follows that run to its end, then sends the message, drops it, or stops that run first and sends it. The message is never lost silently, and a dropped one is handed back to the composer's draft.

## The Composer

The `useChatComposer` hook holds the input draft and submits it through the chat store:

```tsx
import { useChat, useChatComposer } from "@laravel/converse-react";

const thread = useChat(chat);
const { draft, setDraft, submit } = useChatComposer(thread.store);

return (
    <form
        onSubmit={(event) => {
            event.preventDefault();
            submit();
        }}
    >
        <input
            value={draft}
            onChange={(event) => setDraft(event.target.value)}
        />
    </form>
);
```

Submitting clears the draft automatically. The hook also returns the `clear` and `reset` methods.

## Anchoring The Transcript

The `useTranscriptScroll` hook anchors the newest prompt near the top of the transcript while the answer grows:

```tsx
import { useTranscriptScroll } from "@laravel/converse-react";

const { container, spacerStyle, beginTurn } = useTranscriptScroll();

return (
    <div ref={container} className="overflow-y-auto">
        {/* messages */}
        <div style={spacerStyle} />
    </div>
);
```

Give `container` to the scrollable element as its `ref` and render `spacerStyle` on an empty element placed last inside it, then call `beginTurn` right after sending. The anchor is released once the user scrolls. The `<Chat>` component does this for you unless you pass `anchorPrompts={false}`.

You may pass an `offset` to change the distance from the top of the container:

```ts
useTranscriptScroll({ offset: 48 });
```

## The Transport

By default, each message is sent as a JSON `POST` request to `payload.endpoint`, which claims a run for the thread and answers with the run's ID and the thread `offset` its events begin after. Every event on the thread, whichever tab or device sent the turn, is read with a `GET` request to `payload.streamEndpoint` as server-sent events, each carrying its position in the thread as its `id`. The chat keeps that read open while a run on the thread is live, so a turn another tab started keeps arriving after a reload, and its own prompt, which comes back on the same stream, is recognised rather than shown twice. Once nothing is live, the read ends. A dropped connection reconnects from the last event it applied. The CSRF token is discovered for you, from a `csrf-token` meta tag or Laravel's `XSRF-TOKEN` cookie.

When the web connection uses the `poll` transport, the server never holds the read open. Each read returns once it has caught up, and the chat reads again after the interval the server sends, for as long as a run is live.

The payload's `streamEndpoint` is the `converse.{connection}.stream` route with `:thread` standing in for the thread ID, so the page never writes the URL out itself.

The payload's `offset` is the thread position its transcript was rendered at. A chat that reads one follows the thread from there on mount, so a reloaded page picks up an answer that was still arriving without replaying the ones it already shows. The `status` value is `resuming` while that catch-up is in flight, the `session` value holds the thread ID and the offset read so far, and `onSessionChange` reports each move of it. A message sent while a turn from another tab is answering waits for it, as `queue` says, and `cancel` stops whichever run is answering.

You may send the request yourself by passing a `connection`:

```ts
useChat(chat, {
    connection: async ({ body, signal, onEvent }) => {
        // Call `onEvent` with each AG-UI event as it arrives.
    },
});
```

A connection replaces the transport, not the URL, since the endpoint already comes from the payload. This is how a turn may be driven over a WebSocket, or with no server at all. A chat given its own `connection` does not read the `headers`, `csrfToken`, or `credentials` options, so pass those to the connection instead.

## License

Laravel Converse is open-sourced software licensed under the [MIT license](LICENSE.md).
