import { useEffect, useState } from 'react';

const API_URL = import.meta.env.VITE_API_URL;

interface AddressOption {
    id: number;
    corporationName: string;
    addressType: 'phone' | 'email';
    value: string;
}

interface OutboundMessage {
    id: number;
    from: string | null;
    to: string | null;
    body: string;
    providerId: string | null;
    sentAt: string;
}

export default function App() {
    return (
        <main>
            <h1>Devtools</h1>
            <p className="subtitle">
                Fake a customer texting or emailing in — no real recipient is touched. Only runs against a{' '}
                <code>local</code>-environment API.
            </p>
            <SimulateInbound />
            <OutboundViewer />
        </main>
    );
}

function SimulateInbound() {
    const [addresses, setAddresses] = useState<AddressOption[]>([]);
    const [addressesError, setAddressesError] = useState<string | null>(null);
    const [addressId, setAddressId] = useState<number | null>(null);
    const [from, setFrom] = useState('');
    const [subject, setSubject] = useState('');
    const [body, setBody] = useState('');
    const [media, setMedia] = useState<File[]>([]);
    // Bumped after a send so the native file picker forgets the files the
    // state has already dropped. A `<input type="file">` cannot be cleared
    // by rendering, only by being replaced.
    const [pickerKey, setPickerKey] = useState(0);
    const [status, setStatus] = useState<string | null>(null);
    const [sending, setSending] = useState(false);

    useEffect(() => {
        fetch(`${API_URL}/_dev/addresses`)
            .then((response) => {
                if (!response.ok) throw new Error(`${response.status} ${response.statusText}`);
                return response.json() as Promise<AddressOption[]>;
            })
            .then((data) => {
                setAddresses(data);
                setAddressId((current) => current ?? data[0]?.id ?? null);
            })
            .catch((error: Error) => setAddressesError(error.message));
    }, []);

    const address = addresses.find((item) => item.id === addressId) ?? null;
    const isEmail = address?.addressType === 'email';
    // Pictures go to a phone number, so they follow the address type rather
    // than a channel of their own: an MMS is a text with media on it.
    const attached = isEmail ? [] : media;
    const canSend = address !== null && from.trim() !== '' && (body.trim() !== '' || attached.length > 0);

    async function send() {
        if (!address || !canSend) return;

        setSending(true);
        setStatus(null);

        try {
            // Multipart only when there is a file to carry — a plain text
            // stays the JSON post it has always been.
            let payload: BodyInit;
            const headers: HeadersInit = {};

            if (attached.length > 0) {
                const form = new FormData();
                form.set('to', address.value);
                form.set('from', from);
                form.set('body', body);
                attached.forEach((file) => form.append('media[]', file));
                payload = form;
            } else {
                headers['Content-Type'] = 'application/json';
                payload = JSON.stringify(
                    isEmail ? { to: address.value, from, subject: subject || null, text: body } : { to: address.value, from, body },
                );
            }

            const response = await fetch(`${API_URL}/_dev/${isEmail ? 'inbound-email' : 'inbound-sms'}`, {
                method: 'POST',
                headers,
                body: payload,
            });

            if (!response.ok) {
                const problem = await response.json().catch(() => null);
                throw new Error(problem?.message ?? `${response.status} ${response.statusText}`);
            }

            setStatus('Sent.');
            // Only the body and the pictures — the sender and subject
            // usually stay the same across a few fake messages from "the
            // same customer".
            setBody('');
            setMedia([]);
            setPickerKey((current) => current + 1);
        } catch (error) {
            setStatus(error instanceof Error ? error.message : 'Something went wrong.');
        } finally {
            setSending(false);
        }
    }

    return (
        <section>
            <h2>Simulate inbound</h2>

            {addressesError && <p className="error">Couldn't load addresses: {addressesError}</p>}

            <label>
                Address
                <select value={addressId ?? ''} onChange={(e) => setAddressId(Number(e.target.value))}>
                    {addresses.map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.corporationName} — {item.value} ({item.addressType})
                        </option>
                    ))}
                </select>
            </label>

            <label>
                Fake sender ({isEmail ? 'email address' : 'phone number'})
                <input
                    value={from}
                    onChange={(e) => setFrom(e.target.value)}
                    placeholder={isEmail ? 'customer@example.com' : '+45 20 12 34 56'}
                />
            </label>

            {isEmail && (
                <label>
                    Subject
                    <input value={subject} onChange={(e) => setSubject(e.target.value)} placeholder="What's it about?" />
                </label>
            )}

            <label>
                Body
                <textarea value={body} onChange={(e) => setBody(e.target.value)} rows={4} />
            </label>

            {!isEmail && (
                <label>
                    Pictures (MMS)
                    <input
                        type="file"
                        accept="image/*"
                        multiple
                        key={pickerKey}
                        onChange={(e) => setMedia(Array.from(e.target.files ?? []))}
                    />
                    <span className="subtitle">
                        Attached like an inbound MMS and fetched back by the ingest — the path a Danish number
                        can't exercise. Up to 10 images, 10 MB each.
                    </span>
                </label>
            )}

            <button type="button" disabled={sending || !canSend} onClick={send}>
                {sending ? 'Sending…' : 'Send'}
            </button>

            {status && <p className={status === 'Sent.' ? 'success' : 'error'}>{status}</p>}
        </section>
    );
}

function OutboundViewer() {
    const [messages, setMessages] = useState<OutboundMessage[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);

    function refresh() {
        setLoading(true);
        setError(null);

        fetch(`${API_URL}/_dev/outbound`)
            .then((response) => {
                if (!response.ok) throw new Error(`${response.status} ${response.statusText}`);
                return response.json() as Promise<OutboundMessage[]>;
            })
            .then(setMessages)
            .catch((err: Error) => setError(err.message))
            .finally(() => setLoading(false));
    }

    useEffect(refresh, []);

    return (
        <section>
            <h2>
                Outbound SMS{' '}
                <button type="button" onClick={refresh} disabled={loading}>
                    {loading ? 'Refreshing…' : 'Refresh'}
                </button>
            </h2>
            <p className="subtitle">
                What a reply would have put on the wire. Email needs no equivalent here — dev outbound already lands in{' '}
                <a href="http://localhost:8025" target="_blank" rel="noreferrer">
                    Mailpit
                </a>
                .
            </p>

            {error && <p className="error">Couldn't load outbound messages: {error}</p>}

            {messages.length === 0 ? (
                <p className="subtitle">Nothing sent yet.</p>
            ) : (
                <table>
                    <thead>
                        <tr>
                            <th>From</th>
                            <th>To</th>
                            <th>Body</th>
                            <th>Provider id</th>
                            <th>Sent</th>
                        </tr>
                    </thead>
                    <tbody>
                        {messages.map((message) => (
                            <tr key={message.id}>
                                <td>{message.from}</td>
                                <td>{message.to}</td>
                                <td>{message.body}</td>
                                <td className="mono">{message.providerId}</td>
                                <td>{new Date(message.sentAt).toLocaleString()}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </section>
    );
}
