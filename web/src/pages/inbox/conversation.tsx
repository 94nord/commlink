import { api, ApiError } from '@/api/client';
import { useAuth } from '@/auth/AuthContext';
import InputError from '@/components/input-error';
import TagChip from '@/components/tags/tag-chip';
import TagPicker from '@/components/tags/tag-picker';
import type { TagRef } from '@/components/tags/types';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { caseLabel } from '@/pages/cases/types';
import AttachmentView from '@/pages/inbox/attachment';
import { CaseFileChip } from '@/pages/inbox/case-file-chip';
import Composer, { type ComposerHandle } from '@/pages/inbox/composer';
import ConversationTags from '@/pages/inbox/conversation-tags';
import CustomerSheet from '@/pages/inbox/customer-box';
import { EmailMessage } from '@/pages/inbox/email-message';
import LinkCustomerDialog from '@/pages/inbox/link-customer-dialog';
import NoteCard from '@/pages/inbox/note-card';
import NoteComposer from '@/pages/inbox/note-composer';
import {
    formatExact,
    formatTimestamp,
    POLL_MS,
    type CaseRef,
    type ConversationDetail,
    type ConversationSummary,
    type MessageItem,
    type NoteItem,
} from '@/pages/inbox/shared';
import UploadLinkDialog from '@/pages/inbox/upload-link-dialog';
import { formatLongDay, formatTime } from '@/pages/invitations/format';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
    Archive,
    ArchiveRestore,
    ArrowLeft,
    CalendarCheck,
    CircleAlert,
    FolderOpen,
    LoaderCircle,
    Mail,
    Megaphone,
    MessageSquare,
    Paperclip,
    StickyNote,
    X,
} from 'lucide-react';
import { FormEventHandler, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';

type ConversationQueryKey = readonly ['conversations', number, number | null, number | null, number | null];

/**
 * The thread picker's stand-in for "no exchange chosen". A sentinel rather
 * than an empty string because Radix reserves `''` for a cleared value.
 */
const ALL_THREADS = 'all';

/**
 * One conversation: everyone the customer has written from, merged into a
 * single timeline, with the reply box underneath. Which address a reply
 * actually leaves on is the server's decision, not something shown here.
 */

/**
 * The composer's small dropdowns (receiver, reply-in, case): as wide as
 * what they say, so the arrow sits by the text rather than out at the edge.
 */
const COMPOSER_SELECT = 'h-8 w-auto max-w-[16rem] min-w-0 gap-1.5 px-2.5';

export default function ConversationPane({ id, initialDisplayName }: { id: number; initialDisplayName: string | null }) {
    const { t } = useTranslation('inbox');
    const queryClient = useQueryClient();
    const navigate = useNavigate();
    const { user } = useAuth();
    const [isEmpty, setIsEmpty] = useState(true);
    const [resetKey, setResetKey] = useState(0);
    const [error, setError] = useState<string | undefined>();
    const [before, setBefore] = useState<number | null>(null);
    // What is being viewed, in two levels: an address, then one exchange on
    // it. `null` at either level means "everything below here".
    // Both live in the URL (`?identity=`, `?thread=`), so a refresh or a
    // shared link opens the same view.
    const [searchParams, setSearchParams] = useSearchParams();
    const identity = idParam(searchParams.get('identity'));
    const thread = idParam(searchParams.get('thread'));
    const queueView = searchParams.get('view');
    // The sag a reply is about, when the sag's own page sent us here.
    const caseParam = idParam(searchParams.get('case'));
    const setView = (next: { identity?: number | null; thread?: number | null; case?: number | null }) =>
        setSearchParams(
            (current) => {
                const query = new URLSearchParams(current);
                for (const [key, value] of Object.entries(next)) {
                    if (value === null || value === undefined) query.delete(key);
                    else query.set(key, String(value));
                }
                return query;
            },
            { replace: true },
        );
    // Which exchange a reply goes into, while the view has not decided:
    // 'new' starts one, which is the default when no thread is open.
    const [target, setTarget] = useState<number | 'new' | null>(null);
    // Tags to put on the conversation as the reply goes out.
    const [pendingTags, setPendingTags] = useState<TagRef[]>([]);
    // Which channel to send on. Null until somebody says, then derived from
    // wherever the customer last wrote.
    const [sendType, setSendType] = useState<string | null>(null);
    const [subject, setSubject] = useState('');
    // Whether the reply box is unfolded. Folded, it is a single line so the
    // timeline keeps the room while somebody is only reading; anything
    // written, a subject typed or an exchange picked keeps it open.
    const [engaged, setEngaged] = useState(false);
    const formRef = useRef<HTMLFormElement>(null);
    // What the note box at the bottom is holding: 'new' for one being
    // written, an existing note when its pencil was clicked, null when the
    // reply box has the floor. Notes have no channel or thread, so they only
    // make sense — and only show — in the merged view below.
    const [noteTarget, setNoteTarget] = useState<'new' | NoteItem | null>(null);
    const scrollRef = useRef<HTMLDivElement>(null);
    const composerRef = useRef<ComposerHandle>(null);
    // Whether the reader is at the live end of the conversation. Only then
    // does new traffic pull the view down — reading older messages should
    // not be yanked away by an arriving reply.
    const atLiveEnd = useRef(true);
    // Which conversation we have already confirmed as read with the server.
    const confirmedRead = useRef<number | null>(null);

    const {
        data,
        isPlaceholderData,
        error: viewError,
    } = useQuery({
        queryKey: ['conversations', id, before, identity, thread],
        queryFn: () => {
            const query = new URLSearchParams();
            if (before) query.set('before', String(before));
            if (thread) query.set('thread', String(thread));
            else if (identity) query.set('identity', String(identity));
            const suffix = query.size > 0 ? `?${query}` : '';

            return api.get<{ conversation: ConversationDetail }>(`/api/conversations/${id}${suffix}`);
        },
        // Narrowing the view changes the query key. Loading further back
        // (`before` changed, same address/exchange) keeps the old page
        // as-is so the timeline doesn't blank while older messages load in.
        // Switching which address or exchange is open is different: the
        // header-level fields (identities, threads — the server always
        // returns them in full regardless of the filter) still carry over
        // so those don't flash, but the message list resets to empty so the
        // skeleton takes over instead of the *previous* selection's
        // messages sitting under the newly-selected tab.
        placeholderData: (previousData, previousQuery) => {
            if (!previousData) return undefined;

            const prevKey = previousQuery?.queryKey as ConversationQueryKey | undefined;
            if (!prevKey || prevKey[1] !== id) return undefined;

            const [, , , prevIdentity, prevThread] = prevKey;
            if (prevIdentity === identity && prevThread === thread) return previousData;

            return { conversation: { ...previousData.conversation, messages: [], hasMore: false } };
        },
        refetchInterval: before ? false : POLL_MS,
    });

    const conversation = data?.conversation;
    const messages = conversation?.messages ?? [];
    // Placeholder data with no messages in it is the synthesized "switched
    // address/exchange" case above, not a real empty page — that's what
    // should show a skeleton rather than "nothing here yet".
    const messagesLoading = isPlaceholderData && messages.length === 0;

    function scrollToBottom() {
        const el = scrollRef.current;
        if (el) el.scrollTop = el.scrollHeight;
    }

    // A picture only takes up room once it has loaded, which happens after
    // the render that placed it. Without this the timeline stays short by
    // the height of every image in it, leaving the newest messages just
    // below the fold — looking, to the reader, like nothing arrived.
    function pinToBottom() {
        if (atLiveEnd.current) scrollToBottom();
    }

    // Opening a conversation reads it. Say so locally at once, so the queue
    // never claims unread messages you are looking at.
    useEffect(() => {
        queryClient.setQueryData(
            ['conversations'],
            (old?: { conversations: ConversationSummary[] }) =>
                old && {
                    conversations: old.conversations.map((item) => (item.id === id ? { ...item, unreadCount: 0 } : item)),
                },
        );
    }, [id, queryClient]);

    // …then make it stick. A list poll already in flight when the
    // conversation opened was answered before the server recorded the read,
    // so it lands afterwards and puts the count back — invisible while this
    // conversation is selected, but there again the moment you click away.
    // Fetching the request that loaded this pane is what marked it read, so
    // once it has answered the list can be trusted again.
    useEffect(() => {
        if (conversation === undefined || confirmedRead.current === id) return;

        confirmedRead.current = id;
        queryClient.invalidateQueries({ queryKey: ['conversations'], exact: true });
    }, [conversation, id, queryClient]);

    // Opening a conversation starts at the newest message, like every other
    // messaging app.
    useEffect(() => {
        setBefore(null);
        setIsEmpty(true);
        setError(undefined);
        atLiveEnd.current = true;
        scrollToBottom();
    }, [id]);

    // A thread id belongs to one conversation; carrying it to the next would
    // select nothing and 404. The URL's own `identity`/`thread` are dropped
    // by the links into another conversation, which carry only the queue view.
    useEffect(() => {
        setBefore(null);
        setTarget(null);
        setSendType(null);
        setSubject('');
        setNoteTarget(null);
    }, [id]);

    // Follow the conversation as it grows, but only for a reader who is
    // already at the bottom. Deliberately every render rather than only on a
    // new message: the pane's height also changes when the composer clears
    // or an error appears, and staying pinned means re-pinning afterwards.
    useEffect(() => {
        if (atLiveEnd.current) scrollToBottom();
    });

    // Whether anything can still be sent here. The server has already
    // weighed the module, the firm's own address and the history behind this
    // person; all that is left to do is read its answer. An address that is
    // only read-only keeps its history on screen with no way to reply.
    const canReply = conversation?.identities.some((identity) => identity.status === 'active') ?? false;
    const isReadOnly = !!conversation && !canReply;

    const displayName = conversation?.displayName ?? initialDisplayName;
    const identities = conversation?.identities ?? [];
    const openCaseFiles = conversation?.openCaseFiles ?? [];
    // The composer picks no sag: a reply is about one only when the sag's
    // own page sent us here (`?case=`), shown as a chip that can be taken
    // off. Otherwise a message is linked afterwards, from its own chip.
    const fromCase = caseParam !== null ? (openCaseFiles.find((item) => item.id === caseParam) ?? null) : null;
    const threads = conversation?.threads ?? [];
    const threadsById = new Map(threads.map((item) => [item.id, item]));

    // A URL naming an address or exchange this conversation does not have —
    // an old link, one merged away — opens the whole conversation instead
    // of an error or an empty view.
    const staleView =
        ((identity !== null || thread !== null) && viewError instanceof ApiError && viewError.status === 404) ||
        (!!conversation &&
            !isPlaceholderData &&
            ((identity !== null && !identities.some((item) => item.id === identity)) ||
                (thread !== null && !threads.some((item) => item.id === thread))));
    useEffect(() => {
        if (!staleView) return;
        setSearchParams(
            (current) => {
                const query = new URLSearchParams(current);
                query.delete('identity');
                query.delete('thread');
                return query;
            },
            { replace: true },
        );
    }, [staleView, setSearchParams]);

    // The one view with nothing narrowed away — the only place a note
    // belongs, since it is on no address and no thread. `identity`/`thread`
    // rather than the derived `viewedIdentityId` below: a customer reachable
    // only one way still queries and renders as "all" until somebody
    // actually picks a tab.
    const showsAllView = identity === null && thread === null;
    const notes = conversation?.notes ?? [];
    // Which note the box at the bottom is currently holding, so the card it
    // came from can say so.
    const editingNoteId = noteTarget !== null && noteTarget !== 'new' ? noteTarget.id : null;

    // What the timeline actually renders: messages alone in a narrowed view,
    // or messages and notes merged by time in the all view. Building this
    // once here, rather than in the JSX below, is what lets "which exchange
    // did this message start" be computed by walking messages only — a note
    // in between two messages from the same thread must not read as a
    // thread change.
    type TimelineEntry =
        { type: 'message'; key: string; message: MessageItem; subject: string | null } | { type: 'note'; key: string; note: NoteItem };

    const merged: ({ type: 'message'; message: MessageItem } | { type: 'note'; note: NoteItem })[] = showsAllView
        ? [...messages.map((message) => ({ type: 'message' as const, message })), ...notes.map((note) => ({ type: 'note' as const, note }))].sort(
              (a, b) => {
                  const aTime = a.type === 'message' ? a.message.sentAt : a.note.createdAt;
                  const bTime = b.type === 'message' ? b.message.sentAt : b.note.createdAt;
                  return aTime.localeCompare(bTime);
              },
          )
        : messages.map((message) => ({ type: 'message' as const, message }));

    let previousThreadId: number | null = null;
    const timelineEntries: TimelineEntry[] = merged.map((entry) => {
        if (entry.type === 'note') return { type: 'note', key: `n${entry.note.id}`, note: entry.note };

        // Something that came by no channel sits in no exchange at all, so
        // it neither carries a subject nor breaks the run of the exchange
        // around it — same as the note beside it. Leaving `previousThreadId`
        // alone is what keeps the message after it from re-announcing a
        // thread that never ended.
        if (entry.message.threadId === null) {
            return { type: 'message', key: `m${entry.message.id}`, message: entry.message, subject: null };
        }

        // Which exchange each message belongs to is only ambiguous while
        // several are shown merged — a single thread already names itself
        // in the header above. SMS never sets a subject, so it never
        // carries one here either. Shown only on the message that started
        // the thread, not repeated on every reply after it.
        const startsNewThread = thread === null && entry.message.threadId !== previousThreadId;
        const subject = startsNewThread ? (threadsById.get(entry.message.threadId)?.subject ?? null) : null;
        previousThreadId = entry.message.threadId;

        return { type: 'message', key: `m${entry.message.id}`, message: entry.message, subject };
    });

    // The address being viewed, and the exchanges on it. An address is the
    // only place threads mean anything: a number is one unbroken exchange, a
    // mailbox carries several unrelated ones.
    // One address means there is nothing to choose, so it counts as chosen —
    // otherwise the tabs stay hidden, nothing is selected, and a customer
    // reachable only by email never sees their exchanges at all.
    const viewedIdentityId = identity ?? (identities.length === 1 ? identities[0].id : null);
    const selectedIdentity = identities.find((item) => item.id === viewedIdentityId) ?? null;
    const identityThreads = threads.filter((item) => item.identityId === viewedIdentityId);

    // Capabilities come from the address itself, so an address nobody has
    // written to yet still knows it threads and still offers a subject.
    const channelOf = (identityId: number | null) => identities.find((item) => item.id === identityId) ?? null;
    const threadsByKey = selectedIdentity?.threadsByKey ?? false;

    // With one address there is no address row below to carry it, so the
    // header says it beside the name instead.
    const onlyIdentity = identities.length === 1 ? identities[0] : null;

    // Which channel a reply goes out on. Defaults to wherever the customer
    // last wrote — the list is sorted by activity — until somebody says
    // otherwise with the buttons under the composer.
    // A fixed order, not whichever address happens to be first on the
    // record — the same two buttons swapping places between conversations
    // makes people misread which one is selected.
    const CHANNEL_ORDER = ['phone', 'email'];
    const sendableTypes = [...new Set(identities.filter((item) => item.status === 'active').map((item) => item.addressType))].sort(
        (a, b) => CHANNEL_ORDER.indexOf(a) - CHANNEL_ORDER.indexOf(b),
    );
    const effectiveType = selectedIdentity?.addressType ?? sendType ?? threads[0]?.addressType ?? sendableTypes[0] ?? null;

    // Which of that kind. The address chosen above wins; otherwise the one
    // the customer last wrote from, which is where they expect an answer —
    // not merely the first of its type on the record.
    const lastActive = identities.find((item) => item.id === threads[0]?.identityId) ?? null;
    const sendIdentity =
        selectedIdentity?.addressType === effectiveType
            ? selectedIdentity
            : lastActive?.addressType === effectiveType && lastActive.status === 'active'
              ? lastActive
              : (identities.find((item) => item.addressType === effectiveType && item.status === 'active') ?? null);
    const sendThreads = threads.filter((item) => item.identityId === sendIdentity?.id);
    const sendChannel = channelOf(sendIdentity?.id ?? null);
    const sendThreadsByKey = sendChannel?.threadsByKey ?? false;

    // Where the reply lands. A thread open above decides it outright;
    // otherwise the selector below does — and while it has not said
    // anything either, replying goes to whichever exchange on this address
    // is most recently active, never silently to a new one. A new exchange
    // is only what an untouched selector defaults to when there is nothing
    // yet to reply to.
    const latestSendThread = sendThreads[0] ?? null;
    const lockedToThread = thread !== null && sendIdentity?.id === viewedIdentityId;
    const targetedId = lockedToThread
        ? thread
        : target === 'new'
          ? null
          : target !== null
            ? target
            : sendThreadsByKey
              ? (latestSendThread?.id ?? null)
              : null;
    const startingNew = !lockedToThread && sendThreadsByKey && (target === 'new' || (target === null && latestSendThread === null));

    // Formatting follows the channel being written on, never the
    // conversation as a whole — which may span two. Asking whether *any*
    // identity was non-phone is what put `<p>` tags into SMS bodies.
    const canFormat = sendChannel?.supportsRichText ?? false;

    // The bottom bar is a choice only while the view has not made one.
    const showsThreadSelector = sendThreadsByKey && !isReadOnly;
    const showsChannelButtons = sendableTypes.length > 1 && !isReadOnly;
    const receivers = identities.filter((item) => item.addressType === effectiveType && item.status === 'active');
    const showsReceiver = receivers.length > 1;
    const showsConversationTags = !isReadOnly;

    // A nudge, not a block: picking the channel this person has never
    // actually written back on is easy to do without noticing, especially
    // once a conversation has drifted to "reply on whatever's selected".
    // Only worth saying when they *have* replied somewhere — otherwise
    // every brand-new conversation would open with a warning already on it.
    const repliedTypes = new Set(identities.filter((item) => item.hasReplied).map((item) => item.addressType));
    const showsNoReplyWarning =
        showsChannelButtons && effectiveType !== null && !repliedTypes.has(effectiveType) && sendableTypes.some((type) => repliedTypes.has(type));

    // A specific address chosen above settles both which channel and which
    // address a reply uses — offering a second answer down here would let
    // the two disagree about the same message. Only the exchange within it
    // is still open, and only while no thread is open either.
    const addressLocked = identity !== null;

    /**
     * Archive out of the queue, or bring it back. Deliberately does not touch
     * the awaiting clock — that is the timeline's answer, not a button's, so
     * a conversation archived while the customer was still waiting says so
     * again the moment it reopens.
     */
    const setStatus = useMutation({
        mutationFn: (status: 'open' | 'archived') => api.patch(`/api/conversations/${id}`, { status }),
        onSuccess: () => queryClient.invalidateQueries({ queryKey: ['conversations'] }),
    });

    const reply = useMutation({
        mutationFn: () => {
            const composer = composerRef.current!;

            return api.post(`/api/conversations/${id}/messages`, {
                // Always the plain form; the server derives the canonical
                // text from the HTML when there is any, so these can never
                // drift apart.
                body: composer.getText(),
                ...(canFormat ? { bodyHtml: composer.getHTML(), footer: composer.includesFooter() } : {}),
                ...(startingNew ? { newThread: true, subject } : targetedId ? { threadId: targetedId } : {}),
                // A new exchange is created on the address being viewed, not
                // on whichever one the customer last used.
                ...(startingNew && sendIdentity ? { identityId: sendIdentity.id } : {}),
                ...(fromCase ? { caseFileId: fromCase.id } : {}),
                ...(pendingTags.length > 0 ? { tagIds: pendingTags.map((tag) => tag.id) } : {}),
            });
        },
        onSuccess: () => {
            setIsEmpty(true);
            setEngaged(false);
            setResetKey((key) => key + 1);
            setError(undefined);
            setTarget(null);
            setSubject('');
            setPendingTags([]);
            if (caseParam !== null) setView({ case: null });
            queryClient.invalidateQueries({ queryKey: ['cases'] });
            queryClient.invalidateQueries({ queryKey: ['tags'] });

            // Your own message always brings you back to the bottom.
            atLiveEnd.current = true;
            queryClient.invalidateQueries({ queryKey: ['conversations'] });
        },
        onError: (err) => {
            if (err instanceof ApiError) setError(err.fieldError('body') ?? err.fieldError('subject') ?? err.fieldError('tagIds') ?? err.message);
            else throw err;
        },
    });

    // Picking an address drops any exchange chosen inside the previous one,
    // and abandons a half-named new one — both belonged to where you were.
    function selectIdentity(next: number | null) {
        setView({ identity: next, thread: null });
        setBefore(null);
        setTarget(null);
        setSubject('');
        // A note belongs to no address, so narrowing to one leaves the
        // composer with nowhere to show it were it left open.
        if (next !== null) setNoteTarget(null);

        // Picking an address decides the channel below too. Going back to
        // "all channels" decides nothing — it is a widening of the view, not
        // a statement about where to write — so whatever was chosen stays.
        if (next !== null) {
            setSendType(identities.find((item) => item.id === next)?.addressType ?? null);
        }
    }

    function selectThread(next: number | null) {
        setView({ thread: next });
        setBefore(null);
        setTarget(null);
        setSubject('');
        if (next !== null) setNoteTarget(null);
    }

    // Choosing a channel changes only where the reply goes. The view above
    // stays where it was: reading the whole person while answering on one
    // channel is a real thing to want, and yanking the timeline out from
    // under somebody mid-sentence is not.
    //
    // The influence runs the other way — picking an address above selects it
    // here, which is what selectIdentity() does.
    function selectSendType(type: string) {
        setSendType(type);
        setTarget(null);
        setSubject('');
    }

    const expanded = engaged || !isEmpty || subject !== '' || target !== null || caseParam !== null || pendingTags.length > 0 || error !== undefined;

    // Folds back up when the box is left with nothing in it: a click
    // outside, or Escape. Everything it unfolds is drawn inside the form
    // (native selects, no portals), so using it never counts as leaving.
    useEffect(() => {
        if (!engaged) return;

        function onPointerDown(event: PointerEvent) {
            const target_ = event.target as Element;
            // Menus and dialogs opened from the box (line spacing, upload
            // link) render outside it, in portals; using them is not leaving.
            if (target_.closest?.('[role="dialog"], [role="menu"], [data-radix-popper-content-wrapper]')) return;

            if (formRef.current && !formRef.current.contains(target_) && isEmpty && subject === '' && target === null) {
                setEngaged(false);
            }
        }

        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, [engaged, isEmpty, subject, target]);

    const trySend = () => {
        // A new exchange needs a name before it can go anywhere.
        if (isEmpty || (startingNew && subject.trim() === '')) return;

        reply.mutate();
    };

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        trySend();
    };

    // Note, upload link and Send: beside the folded line, or at the end of
    // the addressing row once unfolded.
    const replyActions = (
        <div className="flex shrink-0 items-center gap-1">
            {showsAllView && (
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    onClick={() => setNoteTarget('new')}
                    aria-label={t('add_note')}
                    title={t('add_note')}
                >
                    <StickyNote className="h-4 w-4" />
                </Button>
            )}
            <UploadLinkDialog conversationId={id} />
            <Button disabled={!conversation || reply.isPending || isEmpty || (startingNew && subject.trim() === '')}>
                {reply.isPending && <LoaderCircle className="h-4 w-4 animate-spin" />}
                {t('send')}
            </Button>
        </div>
    );

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <header className="flex items-center gap-3 border-b px-4 py-3">
                <Button variant="ghost" size="icon" className="md:hidden" asChild>
                    <Link to={queueView ? `/inbox?view=${queueView}` : '/inbox'}>
                        <ArrowLeft className="h-4 w-4" />
                        <span className="sr-only">{t('back_to_inbox')}</span>
                    </Link>
                </Button>

                <div className="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-2">
                    {displayName ? <h2 className="truncate font-semibold">{displayName}</h2> : <Skeleton className="h-5 w-32" />}

                    {/* Only when there is no address row underneath to say it,
                        and only when the name is not already the address —
                        which is exactly what a person nobody has named has. */}
                    {onlyIdentity && onlyIdentity.value !== displayName && (
                        <span
                            className={cn(
                                'truncate text-sm',
                                onlyIdentity.status === 'active'
                                    ? 'text-neutral-600 dark:text-neutral-400'
                                    : 'text-neutral-400 dark:text-neutral-600',
                            )}
                            title={onlyIdentity.status === 'active' ? undefined : t('channel_read_only')}
                        >
                            {onlyIdentity.value}
                        </span>
                    )}
                </div>

                {conversation &&
                    (conversation.isAnonymous ? (
                        <LinkCustomerDialog
                            conversationId={conversation.id}
                            address={conversation.displayName}
                            onLinked={(survivingId) => {
                                queryClient.invalidateQueries({ queryKey: ['conversations'] });
                                if (survivingId !== conversation.id) navigate(`/inbox/${survivingId}`);
                            }}
                        />
                    ) : (
                        conversation.customerId !== null && (
                            <CustomerSheet
                                customerId={conversation.customerId}
                                name={displayName ?? ''}
                                identities={conversation.identities}
                                tags={conversation.tags}
                                openCaseFiles={openCaseFiles}
                            />
                        )
                    ))}

                {conversation && (
                    <Button
                        variant="outline"
                        size="sm"
                        className="shrink-0"
                        disabled={setStatus.isPending}
                        onClick={() => setStatus.mutate(conversation.status === 'archived' ? 'open' : 'archived')}
                    >
                        {conversation.status === 'archived' ? <ArchiveRestore className="h-4 w-4" /> : <Archive className="h-4 w-4" />}
                        {t(conversation.status === 'archived' ? 'reopen' : 'archive')}
                    </Button>
                )}
            </header>

            {conversation && <ConversationTags conversationId={conversation.id} tags={conversation.conversationTags ?? []} />}

            {/* One row for both levels of the view: which address on the
                left, which exchange on it on the right. They were two rows
                once, and every row up here is a row the timeline loses.

                Threads only mean something under one address — a number is
                one unbroken exchange, a mailbox carries several — so the
                exchange picker is drawn only for an address that threads.
                Its trigger names the open exchange, so nothing below has to
                repeat it as a title. */}
            {(identities.length > 1 || (threadsByKey && identityThreads.length > 0)) && (
                <div className="flex items-center gap-2 border-b px-4 py-2">
                    {identities.length > 1 && (
                        <div className="flex min-w-0 flex-1 items-center gap-2 overflow-x-auto" role="group" aria-label={t('addresses_label')}>
                            <Button
                                variant={identity === null ? 'default' : 'outline'}
                                size="sm"
                                className="shrink-0"
                                onClick={() => selectIdentity(null)}
                            >
                                {t('all_addresses')}
                            </Button>
                            {identities.map((item) => (
                                <Button
                                    key={item.id}
                                    variant={identity === item.id ? 'default' : 'outline'}
                                    size="sm"
                                    className="shrink-0 gap-1.5"
                                    onClick={() => selectIdentity(item.id)}
                                    title={item.status === 'active' ? undefined : t('channel_read_only')}
                                >
                                    {item.addressType === 'email' ? (
                                        <Mail className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    ) : (
                                        <MessageSquare className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                    )}
                                    {item.value}
                                    {item.unreadCount > 0 && (
                                        <span className="ml-1 text-xs opacity-70" aria-label={t('unread_on_address', { count: item.unreadCount })}>
                                            {item.unreadCount}
                                        </span>
                                    )}
                                </Button>
                            ))}
                        </div>
                    )}

                    {threadsByKey && identityThreads.length > 0 && (
                        <div className={cn('min-w-0', identities.length > 1 ? 'shrink-0' : 'flex-1')}>
                            <Select
                                value={thread === null ? ALL_THREADS : String(thread)}
                                onValueChange={(value) => selectThread(value === ALL_THREADS ? null : Number(value))}
                            >
                                <SelectTrigger className="h-8 w-auto max-w-[20rem] shrink-0" aria-label={t('threads_label')}>
                                    <SelectValue />
                                </SelectTrigger>
                                {/* Named as well as the trigger: the composer's own
                                    "Regarding" select lists these same subjects, so
                                    the open list needs to be tellable from it. */}
                                <SelectContent aria-label={t('threads_label')}>
                                    <SelectItem value={ALL_THREADS}>{t('all_threads')}</SelectItem>
                                    {identityThreads.map((item) => (
                                        <SelectItem key={item.id} value={String(item.id)}>
                                            {item.subject ?? t('untitled_thread')}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    )}
                </div>
            )}

            <div
                ref={scrollRef}
                data-slot="timeline"
                onScroll={(e) => {
                    const el = e.currentTarget;
                    atLiveEnd.current = el.scrollHeight - el.scrollTop - el.clientHeight < 120;
                }}
                className="min-h-0 flex-1 overflow-y-auto px-4 py-6"
            >
                {conversation?.hasMore && (
                    <div className="mb-4 flex justify-center">
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => {
                                atLiveEnd.current = false;
                                setBefore(messages[0]?.id ?? null);
                            }}
                        >
                            {t('load_earlier')}
                        </Button>
                    </div>
                )}

                {!conversation || messagesLoading ? (
                    <MessageListSkeleton />
                ) : messages.length === 0 ? (
                    <p className="text-sm text-neutral-600 dark:text-neutral-400">{t('nothing_here_yet')}</p>
                ) : (
                    <ul className="space-y-4">
                        {timelineEntries.map((entry) =>
                            entry.type === 'note' ? (
                                <NoteCard
                                    key={entry.key}
                                    note={entry.note}
                                    conversationId={id}
                                    isEditing={editingNoteId === entry.note.id}
                                    onEdit={() => setNoteTarget(entry.note)}
                                />
                            ) : (
                                <Bubble
                                    key={entry.key}
                                    message={entry.message}
                                    subject={entry.subject}
                                    conversationId={id}
                                    customerName={displayName ?? null}
                                    openCaseFiles={openCaseFiles}
                                    onMediaLoad={pinToBottom}
                                />
                            ),
                        )}
                    </ul>
                )}
            </div>

            {isReadOnly ? (
                /* Frozen, not gone: the timeline above stays exactly as it
                   was, and the box that would answer it is replaced by the
                   reason it cannot. */
                <div className="border-t p-4">
                    <p className="text-sm text-neutral-600 dark:text-neutral-400">{t('channel_read_only')}</p>
                </div>
            ) : showsAllView && noteTarget !== null ? (
                <NoteComposer
                    // Content is read once at mount, so switching between
                    // notes (or from a note to a new one) has to remount.
                    key={noteTarget === 'new' ? 'new' : noteTarget.id}
                    conversationId={id}
                    note={noteTarget === 'new' ? null : noteTarget}
                    onCancel={() => setNoteTarget(null)}
                />
            ) : (
                <form
                    ref={formRef}
                    onSubmit={submit}
                    onKeyDown={(e) => {
                        // Escape folds an empty box back to its single line.
                        if (e.key === 'Escape' && isEmpty && subject === '' && target === null) {
                            setEngaged(false);
                            (document.activeElement as HTMLElement | null)?.blur();
                        }
                    }}
                    className={cn('border-t', expanded ? 'p-4' : 'px-4 py-3')}
                >
                    {/* Folded: the text line and the actions side by side.
                        Unfolded: the full box, then one row holding where
                        the reply goes on the left and the actions on the
                        right — two rows' worth of controls in one. */}
                    <div className={cn(!expanded && 'flex items-center gap-2')}>
                        <div className={cn(!expanded && 'min-w-0 flex-1')}>
                            <Composer
                                // canFormat is in the key too: it changes StarterKit's
                                // extension set inside Composer, and TipTap only
                                // reads that at mount — switching from an SMS thread
                                // to an email one otherwise left the same editor
                                // instance behind, built without the bold/list/link
                                // marks at all, so the toolbar looked live but every
                                // button was a silent no-op.
                                key={`${id}:${resetKey}:${canFormat}`}
                                ref={composerRef}
                                placeholder={t('reply_placeholder')}
                                ariaLabel={t('reply_aria')}
                                canFormat={canFormat}
                                // Email only: canFormat follows the channel, and
                                // the key above remounts on a channel change.
                                signature={canFormat ? user?.email_footer_html : null}
                                disabled={!conversation}
                                onSubmit={trySend}
                                onEmptyChange={setIsEmpty}
                                compact={!expanded}
                                onFocus={() => setEngaged(true)}
                                subject={
                                    startingNew
                                        ? {
                                              value: subject,
                                              placeholder: t('subject_placeholder'),
                                              label: t('subject_label'),
                                              onChange: setSubject,
                                          }
                                        : undefined
                                }
                            />
                        </div>
                        {!expanded && replyActions}
                    </div>

                    {expanded && (
                        <>
                            <InputError message={error} className="mt-2" />

                            <div className="mt-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
                                {/* Where this reply is going, in the order the decision
                                is actually made: which channel, which of that
                                person's addresses, which exchange on it. Only the
                                parts with something to choose are drawn. */}
                                {(showsChannelButtons || showsReceiver || showsThreadSelector || showsConversationTags || fromCase) && (
                                    <div className="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-2">
                                        {showsChannelButtons && (
                                            <div className="flex items-center gap-2">
                                                <span id="send-as-label" className="text-xs text-neutral-600 dark:text-neutral-400">
                                                    {t('send_on_label')}
                                                </span>
                                                <div className="flex items-center gap-1" role="group" aria-labelledby="send-as-label">
                                                    {sendableTypes.map((type) => (
                                                        <Button
                                                            key={type}
                                                            type="button"
                                                            size="sm"
                                                            className="h-8"
                                                            variant={effectiveType === type ? 'default' : 'outline'}
                                                            disabled={addressLocked}
                                                            onClick={() => selectSendType(type)}
                                                        >
                                                            {t(type === 'phone' ? 'channel_sms' : 'channel_email')}
                                                        </Button>
                                                    ))}
                                                </div>
                                            </div>
                                        )}

                                        {showsReceiver && (
                                            <div className="flex items-center gap-2">
                                                <label htmlFor="reply-receiver" className="text-xs text-neutral-600 dark:text-neutral-400">
                                                    {t('receiver_label')}
                                                </label>
                                                <Select
                                                    value={sendIdentity ? String(sendIdentity.id) : undefined}
                                                    disabled={addressLocked}
                                                    onValueChange={(value) => selectIdentity(Number(value))}
                                                >
                                                    <SelectTrigger id="reply-receiver" className={COMPOSER_SELECT}>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {receivers.map((item) => (
                                                            <SelectItem key={item.id} value={String(item.id)}>
                                                                {item.value}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        )}

                                        {showsThreadSelector && (
                                            <div className="flex min-w-0 items-center gap-2">
                                                <label htmlFor="reply-target" className="shrink-0 text-xs text-neutral-600 dark:text-neutral-400">
                                                    {t('reply_target')}
                                                </label>
                                                <Select
                                                    value={lockedToThread ? String(thread) : targetedId ? String(targetedId) : 'new'}
                                                    disabled={lockedToThread}
                                                    onValueChange={(value) => setTarget(value === 'new' ? 'new' : Number(value))}
                                                >
                                                    <SelectTrigger id="reply-target" className={COMPOSER_SELECT}>
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {/* Default, because "all exchanges" is
                                                        not somewhere a message can go. */}
                                                        <SelectItem value="new">{t('new_thread')}</SelectItem>
                                                        {sendThreads.map((item) => (
                                                            <SelectItem key={item.id} value={String(item.id)}>
                                                                {item.subject ?? t('untitled_thread')}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                            </div>
                                        )}

                                        {fromCase && (
                                            <span className="bg-muted inline-flex h-8 max-w-[16rem] min-w-0 items-center gap-1.5 rounded-md px-2 text-xs">
                                                <FolderOpen className="h-3.5 w-3.5 shrink-0" aria-hidden />
                                                <span className="truncate">{t('reply_about_case', { case: caseLabel(fromCase) })}</span>
                                                <button
                                                    type="button"
                                                    onClick={() => setView({ case: null })}
                                                    className="text-muted-foreground hover:text-foreground -mr-1 rounded p-0.5"
                                                    aria-label={t('reply_about_case_remove')}
                                                >
                                                    <X className="h-3 w-3" />
                                                </button>
                                            </span>
                                        )}

                                        {showsConversationTags && (
                                            <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                                {pendingTags.map((tag) => (
                                                    <TagChip
                                                        key={tag.id}
                                                        tag={tag}
                                                        onRemove={() => setPendingTags((current) => current.filter((item) => item.id !== tag.id))}
                                                    />
                                                ))}
                                                <TagPicker
                                                    exclude={[...pendingTags, ...(conversation?.conversationTags ?? [])].map((tag) => tag.id)}
                                                    label={t('tag_conversation')}
                                                    onPick={(tag) => {
                                                        setPendingTags((current) => [...current, tag]);
                                                        setEngaged(true);
                                                    }}
                                                    triggerVariant="ghost"
                                                    triggerClassName="h-8 px-2 text-xs"
                                                />
                                            </div>
                                        )}
                                    </div>
                                )}
                                {replyActions}
                            </div>

                            {showsNoReplyWarning && (
                                <p className="mt-1 text-xs text-red-600 dark:text-red-400">
                                    {t('channel_no_reply_warning', { channel: t(effectiveType === 'phone' ? 'channel_sms' : 'channel_email') })}
                                </p>
                            )}
                        </>
                    )}
                </form>
            )}
        </div>
    );
}

/** A positive id from the URL, or null for anything else. */
function idParam(value: string | null): number | null {
    const id = Number(value);
    return value !== null && Number.isInteger(id) && id > 0 ? id : null;
}

/** Stand-ins for a handful of bubbles, shaped like the real ones so the timeline doesn't jump once data arrives. */
function MessageListSkeleton() {
    const bubbles = ['w-40', 'w-56 justify-self-end', 'w-32', 'w-48 justify-self-end', 'w-36'];

    return (
        <ul className="space-y-4">
            {bubbles.map((width, i) => (
                <li key={i} className={cn('flex', width.includes('justify-self-end') && 'justify-end')}>
                    <Skeleton className={cn('h-10 rounded-xl', width.replace('justify-self-end', ''))} />
                </li>
            ))}
        </ul>
    );
}

function Bubble({
    message,
    subject,
    conversationId,
    customerName,
    openCaseFiles,
    onMediaLoad,
}: {
    message: MessageItem;
    subject: string | null;
    conversationId: number;
    customerName: string | null;
    openCaseFiles: CaseRef[];
    onMediaLoad: () => void;
}) {
    const { t, i18n } = useTranslation('inbox');
    const outbound = message.direction === 'outbound';

    // Nobody wrote this: it is what a recipient did on their booking page,
    // said as a line between the messages rather than as one of them.
    if (message.bookingNotice) {
        const notice = message.bookingNotice;
        return (
            <li className="flex justify-center">
                <p className="flex max-w-[90%] items-center gap-1.5 rounded-full border px-3 py-1 text-xs text-neutral-600 dark:text-neutral-400">
                    <CalendarCheck className="h-3.5 w-3.5 shrink-0" aria-hidden />
                    <span>
                        {t(`booking_notice_${notice.kind}`, {
                            day: notice.startsAt ? formatLongDay(notice.startsAt, notice.timezone, i18n.language) : '',
                            time: notice.startsAt ? formatTime(notice.startsAt, notice.timezone, i18n.language) : '',
                            title: notice.invitationTitle,
                            actor: notice.actor,
                        })}
                    </span>
                    <span className="text-neutral-400">· {formatTimestamp(message.sentAt)}</span>
                </p>
            </li>
        );
    }

    // Nor this: an earlier message bounced. Said as a line, in red, because
    // the firm otherwise believes the customer was told.
    if (message.deliveryFailure) {
        const failure = message.deliveryFailure;
        return (
            <li className="flex justify-center">
                <p className="flex max-w-[90%] items-start gap-1.5 rounded-2xl border border-red-200 px-3 py-1 text-xs text-red-700 dark:border-red-900 dark:text-red-400">
                    <CircleAlert className="mt-px h-3.5 w-3.5 shrink-0" aria-hidden />
                    <span className="break-words">
                        {t('delivery_failed_notice', { address: failure.address ?? '' })}
                        {failure.reason ? ` ${failure.reason}` : ''}
                    </span>
                    <span className="shrink-0 text-red-400">· {formatTimestamp(message.sentAt)}</span>
                </p>
            </li>
        );
    }

    // An email reads as a short letter, not a bubble — see EmailMessage.
    if (message.email) {
        return (
            <EmailMessage
                message={message}
                conversationId={conversationId}
                customerName={customerName}
                subject={subject}
                openCaseFiles={openCaseFiles}
                onMediaLoad={onMediaLoad}
            />
        );
    }

    const images = message.attachments.filter((attachment) => attachment.contentType.startsWith('image/'));
    const files = message.attachments.filter((attachment) => !attachment.contentType.startsWith('image/'));

    // A text message: a compact bubble with its tail corner toward whoever
    // sent it, the firm's on a muted fill and the customer's on the card
    // surface with a hairline — the same two tones as an email card, so the
    // sides read the same way whichever channel carried them. Who and when
    // sit under the bubble, quietly.
    return (
        <li className={cn('group flex flex-col gap-1', outbound ? 'items-end' : 'items-start')}>
            <div
                className={cn(
                    'max-w-[min(32rem,75%)] rounded-2xl px-3.5 py-2 text-sm leading-relaxed',
                    outbound ? 'bg-muted rounded-br-md' : 'bg-card rounded-bl-md border',
                )}
            >
                {message.invitation && (
                    <p className="text-muted-foreground mb-1.5 flex items-center gap-1 text-xs font-medium">
                        <CalendarCheck className="h-3.5 w-3.5 shrink-0" aria-hidden />
                        <Link to={`/invitations/${message.invitation.id}`} className="truncate underline-offset-2 hover:underline">
                            {t('invitation_chip', { title: message.invitation.title })}
                        </Link>
                    </p>
                )}
                {message.broadcast && (
                    <p className="text-muted-foreground mb-1.5 flex items-center gap-1 text-xs font-medium">
                        <Megaphone className="h-3.5 w-3.5 shrink-0" aria-hidden />
                        <Link to={`/inbox/broadcasts/${message.broadcast.id}`} className="truncate underline-offset-2 hover:underline">
                            {t('broadcast_chip', { subject: message.broadcast.subject })}
                        </Link>
                    </p>
                )}
                {(images.length > 0 || files.length > 0) && (
                    <div className={cn('space-y-1', message.body !== '' && 'mb-1.5')}>
                        {/* Several images from one text read as a set — a grid
                            says so at a glance instead of a long scroll. */}
                        {images.length > 0 && (
                            <div className={cn(images.length > 1 && 'grid grid-cols-2 gap-1')}>
                                {images.map((attachment) => (
                                    <AttachmentView key={attachment.id} attachment={attachment} onMediaLoad={onMediaLoad} />
                                ))}
                            </div>
                        )}
                        {files.map((attachment) => (
                            <AttachmentView key={attachment.id} attachment={attachment} onMediaLoad={onMediaLoad} />
                        ))}
                    </div>
                )}
                {/* A picture texted on its own has no caption to show. */}
                {message.bodyHtml ? (
                    <div className="rich-body break-words" dangerouslySetInnerHTML={{ __html: message.bodyHtml }} />
                ) : (
                    message.body !== '' && <p className="break-words whitespace-pre-wrap">{message.body}</p>
                )}
            </div>
            <div className="text-muted-foreground flex items-center gap-1 px-1 text-xs" title={formatExact(message.sentAt)}>
                <ChannelIcon channel={message.channel} />
                <span className="tabular-nums">
                    {message.author ? `${message.author.name} · ` : ''}
                    {formatTimestamp(message.sentAt)}
                </span>
                {message.automatic && <span>· {t('automatic_reply')}</span>}
                <CaseFileChip message={message} conversationId={conversationId} openCaseFiles={openCaseFiles} className="ml-2" />
            </div>
        </li>
    );
}

/**
 * Which transport a message went out on — only worth a glance, so an icon
 * rather than a label. A null channel is not a missing value: it says
 * nothing carried this, which is what an upload link hands over.
 */
function ChannelIcon({ channel }: { channel: string | null }) {
    const { t } = useTranslation('inbox');

    if (channel === null) {
        return <Paperclip className="h-3 w-3 shrink-0" aria-label={t('channel_upload')} />;
    }

    const Icon = channel === 'email' ? Mail : MessageSquare;

    return <Icon className="h-3 w-3 shrink-0" aria-label={t(channel === 'email' ? 'channel_email' : 'channel_sms')} />;
}
