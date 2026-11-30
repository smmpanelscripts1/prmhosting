import React, { useCallback, useEffect, useRef, useState } from 'react';
import tw from 'twin.macro';
import { ServerContext } from '@/state/server';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';
import { Button } from '@/components/elements/button/index';
import http from '@/api/http';
import FlashMessageRender from '@/components/FlashMessageRender';
import useFlash from '@/plugins/useFlash';

type CronLine = {
    index: number;
    type: string;
    raw: string;
    minute?: string;
    hour?: string;
    dom?: string;
    month?: string;
    dow?: string;
    command?: string;
};

type ManualStatus = {
    status?: string;
    output?: string;
    exit_code?: number | null;
};

type CronPayload = {
    path?: string;
    exists?: boolean;
    enabled?: boolean;
    content?: string;
    lines?: CronLine[];
    manual?: ManualStatus;
    log_tail?: string;
    note?: string;
};

export default () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const { clearFlashes, addFlash, clearAndAddHttpError } = useFlash();
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [enabled, setEnabled] = useState(false);
    const [content, setContent] = useState('');
    const [path, setPath] = useState('/crontab');
    const [exists, setExists] = useState(false);
    const [lines, setLines] = useState<CronLine[]>([]);
    const [logTail, setLogTail] = useState('');
    const [manual, setManual] = useState<ManualStatus>({ status: 'idle', output: '' });
    const [note, setNote] = useState('');
    const pollRef = useRef<ReturnType<typeof setInterval> | null>(null);

    const apply = useCallback((data: CronPayload) => {
        setEnabled(!!data.enabled);
        setContent(data.content || '');
        setPath(data.path || '/crontab');
        setExists(!!data.exists);
        setLines(data.lines || []);
        setLogTail(data.log_tail || '');
        setManual(data.manual || { status: 'idle', output: '' });
        setNote(data.note || '');
    }, []);

    const load = useCallback(() => {
        setLoading(true);
        clearFlashes('prm-hosting-cron');
        http
            .get<CronPayload>(`/api/client/extensions/prmhosting/servers/${uuid}/hosting/cron`)
            .then(({ data }) => apply(data))
            .catch((error) => clearAndAddHttpError({ key: 'prm-hosting-cron', error }))
            .finally(() => setLoading(false));
    }, [uuid, clearFlashes, clearAndAddHttpError, apply]);

    useEffect(() => {
        load();
        return () => {
            if (pollRef.current) clearInterval(pollRef.current);
        };
    }, [load]);

    const stopPoll = () => {
        if (pollRef.current) {
            clearInterval(pollRef.current);
            pollRef.current = null;
        }
    };

    const pollStatus = () => {
        stopPoll();
        let ticks = 0;
        pollRef.current = setInterval(() => {
            ticks += 1;
            http
                .get<ManualStatus>(`/api/client/extensions/prmhosting/servers/${uuid}/hosting/cron/status`)
                .then(({ data }) => {
                    setManual(data);
                    const st = String(data.status || '');
                    if (st.startsWith('done') || st.startsWith('error') || ticks >= 30) {
                        stopPoll();
                        if (ticks >= 30 && !st.startsWith('done') && !st.startsWith('error')) {
                            addFlash({
                                key: 'prm-hosting-cron',
                                type: 'warning',
                                message:
                                    'Zaman aşımı — cron-engine çalışıyor mu? CRON_STATUS=1 ve sunucu online olmalı.',
                            });
                        }
                        load();
                    }
                })
                .catch(() => {
                    /* keep polling briefly */
                });
        }, 1000);
    };

    const save = () => {
        setBusy(true);
        clearFlashes('prm-hosting-cron');
        http
            .put<{ ok?: boolean; cron?: CronPayload }>(
                `/api/client/extensions/prmhosting/servers/${uuid}/hosting/cron`,
                { content, enabled }
            )
            .then(({ data }) => {
                if (data.cron) apply(data.cron);
                addFlash({
                    key: 'prm-hosting-cron',
                    type: 'success',
                    message: enabled
                        ? 'Crontab kaydedildi. CRON_STATUS açıldı (egg restart gerekebilir).'
                        : 'Crontab kaydedildi. Cron kapalı.',
                });
            })
            .catch((error) => clearAndAddHttpError({ key: 'prm-hosting-cron', error }))
            .finally(() => setBusy(false));
    };

    const runLine = (line: CronLine) => {
        if (line.type !== 'job' || !line.command) return;
        setBusy(true);
        clearFlashes('prm-hosting-cron');
        setManual({ status: 'queued', output: '' });
        http
            .post<{ ok?: boolean; hint?: string; command?: string }>(
                `/api/client/extensions/prmhosting/servers/${uuid}/hosting/cron/run`,
                { line: line.index }
            )
            .then(({ data }) => {
                addFlash({
                    key: 'prm-hosting-cron',
                    type: 'success',
                    message: data.hint || 'Manuel çalıştırma kuyruğa alındı.',
                });
                pollStatus();
            })
            .catch((error) => clearAndAddHttpError({ key: 'prm-hosting-cron', error }))
            .finally(() => setBusy(false));
    };

    const jobs = lines.filter((l) => l.type === 'job');

    if (loading) {
        return (
            <ServerContentBlock title={'Hosting Cron'}>
                <Spinner centered />
            </ServerContentBlock>
        );
    }

    return (
        <ServerContentBlock title={'Hosting Cron'}>
            <FlashMessageRender byKey={'prm-hosting-cron'} css={tw`mb-4`} />
            <p css={tw`text-sm text-neutral-300 mb-4`}>
                Nginx egg <code>crontab</code> dosyası. Panel <strong>Schedules</strong> ile karıştırma — bu container
                içi cron.
                {note ? ` ${note}` : ''}
            </p>

            <div css={tw`bg-neutral-700 rounded p-4 mb-4 space-y-3`}>
                <div css={tw`flex flex-wrap items-center gap-3 text-sm`}>
                    <label css={tw`flex items-center gap-2 text-neutral-100 cursor-pointer`}>
                        <input type={'checkbox'} checked={enabled} onChange={(e) => setEnabled(e.target.checked)} />
                        CRON_STATUS açık
                    </label>
                    <span css={tw`text-neutral-400 font-mono text-xs`}>
                        {path} {exists ? '(var)' : '(yok — kaydedince oluşur)'}
                    </span>
                </div>

                <div>
                    <div css={tw`text-xs uppercase text-neutral-400 font-semibold mb-2`}>
                        Job listesi ({jobs.length})
                    </div>
                    {jobs.length === 0 ? (
                        <p css={tw`text-sm text-neutral-400`}>Henüz cron satırı yok.</p>
                    ) : (
                        <div css={tw`space-y-2`}>
                            {jobs.map((line) => (
                                <div
                                    key={line.index}
                                    css={tw`bg-neutral-800 border border-neutral-600 rounded p-3 flex flex-col md:flex-row md:items-center gap-2`}
                                >
                                    <div css={tw`font-mono text-xs text-neutral-300 flex flex-wrap gap-1`}>
                                        <span css={tw`bg-neutral-900 px-1.5 py-0.5 rounded`}>{line.minute}</span>
                                        <span css={tw`bg-neutral-900 px-1.5 py-0.5 rounded`}>{line.hour}</span>
                                        <span css={tw`bg-neutral-900 px-1.5 py-0.5 rounded`}>{line.dom}</span>
                                        <span css={tw`bg-neutral-900 px-1.5 py-0.5 rounded`}>{line.month}</span>
                                        <span css={tw`bg-neutral-900 px-1.5 py-0.5 rounded`}>{line.dow}</span>
                                    </div>
                                    <code css={tw`flex-1 text-xs text-neutral-100 break-all`}>{line.command}</code>
                                    <Button
                                        variant={Button.Variants.Secondary}
                                        disabled={busy}
                                        onClick={() => runLine(line)}
                                    >
                                        Run Now
                                    </Button>
                                </div>
                            ))}
                        </div>
                    )}
                </div>

                <div>
                    <label css={tw`text-xs uppercase text-neutral-400 font-semibold`}>Crontab (düzenle)</label>
                    <textarea
                        css={tw`mt-1 w-full bg-neutral-800 border border-neutral-600 rounded px-3 py-2 text-sm font-mono min-h-[160px]`}
                        value={content}
                        onChange={(e) => setContent(e.target.value)}
                        placeholder={'* * * * * cd /home/container && php artisan schedule:run >> /home/container/logs/scheduler.log 2>&1'}
                    />
                </div>

                <div css={tw`flex gap-2`}>
                    <Button onClick={save} disabled={busy}>
                        {busy ? 'Kaydediliyor…' : 'Kaydet'}
                    </Button>
                    <Button.Text onClick={load} disabled={busy}>
                        Yenile
                    </Button.Text>
                </div>
            </div>

            <div css={tw`bg-neutral-700 rounded p-4 mb-4`}>
                <div css={tw`flex items-center justify-between mb-2`}>
                    <h3 css={tw`text-sm font-semibold text-neutral-100 m-0`}>Manuel çıktı</h3>
                    <span css={tw`text-xs font-mono text-neutral-400`}>{manual.status || 'idle'}</span>
                </div>
                <pre
                    css={tw`bg-neutral-900 border border-neutral-600 rounded p-3 text-xs text-neutral-200 whitespace-pre-wrap break-all max-h-80 overflow-auto m-0`}
                >
                    {manual.output || '(henüz yok — bir satırda Run Now)'}
                </pre>
            </div>

            <div css={tw`bg-neutral-700 rounded p-4`}>
                <h3 css={tw`text-sm font-semibold text-neutral-100 mb-2`}>cron.log (son)</h3>
                <pre
                    css={tw`bg-neutral-900 border border-neutral-600 rounded p-3 text-xs text-neutral-200 whitespace-pre-wrap break-all max-h-64 overflow-auto m-0`}
                >
                    {logTail || '(boş)'}
                </pre>
            </div>
        </ServerContentBlock>
    );
};
