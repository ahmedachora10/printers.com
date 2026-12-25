import { useEffect, useRef, useState } from 'react';

function readCookie(name: string): string {
    const match = document.cookie.split('; ').find((row) => row.startsWith(name + '='));

    return match ? decodeURIComponent(match.split('=').slice(1).join('=')) : '';
}

/**
 * Reads the output of a long command from the server line by line.
 *
 * Shared by two doors — the full deployment and the single commands — with two details not to
 * forget: the Accept header starts with application/json or a validation error comes back as a full
 * page, and whatever is not of type text/plain is not output, so it is not pushed to the box (a
 * redirect followed by fetch comes back 200 and looks like success).
 */
export function useConsoleStream() {
    const [output, setOutput] = useState('');
    const [running, setRunning] = useState(false);
    const [result, setResult] = useState<'success' | 'failure' | null>(null);
    const [errors, setErrors] = useState<string[]>([]);

    const consoleRef = useRef<HTMLPreElement>(null);

    // The output is followed to its end as long as it is being written.
    useEffect(() => {
        consoleRef.current?.scrollTo({ top: consoleRef.current.scrollHeight });
    }, [output]);

    // Closing the tab during execution does not stop it on the server, but blinds its owner to it.
    useEffect(() => {
        if (!running) {
            return;
        }

        const warn = (event: BeforeUnloadEvent) => event.preventDefault();
        window.addEventListener('beforeunload', warn);

        return () => window.removeEventListener('beforeunload', warn);
    }, [running]);

    const start = async (url: string, payload: unknown) => {
        setRunning(true);
        setResult(null);
        setErrors([]);
        setOutput('');

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json, text/plain',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': readCookie('XSRF-TOKEN'),
                },
                body: JSON.stringify(payload),
            });

            const streaming = response.headers.get('content-type')?.includes('text/plain') ?? false;

            if (!response.ok || !response.body || !streaming) {
                const body = await response.json().catch(() => null);

                setErrors(
                    body?.errors
                        ? Object.values(body.errors as Record<string, string[] | string>)
                              .flat()
                              .map(String)
                        : [body?.message ?? 'تعذّر بدء التنفيذ (' + response.status + ').'],
                );
                setResult('failure');

                return;
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let text = '';

            for (;;) {
                const { done, value } = await reader.read();

                if (done) {
                    break;
                }

                text += decoder.decode(value, { stream: true });
                setOutput(text);
            }

            // The response headers preceded the whole execution, so the verdict comes from the
            // closing line alone.
            setResult(text.includes('== اكتمل النشر ==') ? 'success' : 'failure');
        } catch (error) {
            setErrors([error instanceof Error ? error.message : 'انقطع الاتصال بالخادم.']);
            setResult('failure');
        } finally {
            setRunning(false);
        }
    };

    return { output, running, result, errors, consoleRef, start };
}
