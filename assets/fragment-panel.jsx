import { Upload } from 'tus-js-client';

const { registerPlugin } = wp.plugins;
const { PluginDocumentSettingPanel, store: editorStore } = wp.editor;
const { FormFileUpload, Notice, RadioControl, TextControl } = wp.components;
const { useDispatch, useSelect } = wp.data;
const { useEffect, useState } = wp.element;
const apiFetch = wp.apiFetch;

const STATES = {
    processing: 'Bunny verwerkt de video. Je kunt al publiceren: de video, de duur en de afbeelding verschijnen vanzelf zodra Bunny klaar is.',
    failed: 'Bunny kon deze video niet verwerken. Upload hem opnieuw.',
    unknown: 'De videostatus is niet beschikbaar. Controleer de Bunny-link of probeer het later opnieuw.',
};
const LOCK = 'zw-fragment-upload';
const PANEL = 'zw-fragment/zw-fragment';

function uploadToBunny(file, ticket, onProgress) {
    return new Promise((resolve, reject) => {
        new Upload(file, {
            endpoint: 'https://video.bunnycdn.com/tusupload',
            retryDelays: [0, 3000, 10000, 30000, 60000],
            // The signature belongs to one video, so a new page cannot resume this upload anyway.
            storeFingerprintForResuming: false,
            headers: {
                AuthorizationSignature: ticket.signature,
                AuthorizationExpire: String(ticket.expire),
                VideoId: ticket.videoId,
                LibraryId: String(ticket.libraryId),
            },
            metadata: { filetype: file.type, title: ticket.title },
            onProgress: (sent, total) => onProgress(Math.floor((sent / total) * 100)),
            onSuccess: resolve,
            onError: reject,
        }).start();
    });
}

function FragmentPanel() {
    const { postId, title, meta, opened, canUpload } = useSelect((select) => ({
        postId: select(editorStore).getCurrentPostId(),
        title: select(editorStore).getEditedPostAttribute('title'),
        meta: select(editorStore).getEditedPostAttribute('meta'),
        opened: select(editorStore).isEditorPanelOpened(PANEL),
        canUpload: select('core').canUser('create', { kind: 'postType', name: 'attachment' }),
    }));
    const { editPost, lockPostSaving, unlockPostSaving, toggleEditorPanelOpened } = useDispatch(editorStore);
    const [progress, setProgress] = useState(null);
    const [error, setError] = useState('');
    const [state, setState] = useState('');
    const type = meta?.fragment_type;
    const url = meta?.fragment_url ?? '';
    const uploading = progress !== null;
    const setMeta = (key, value) => editPost({ meta: { [key]: value } });

    // The panel holds what a fragment is about, so it opens with the editor.
    useEffect(() => {
        if (!opened) {
            toggleEditorPanelOpened(PANEL);
        }
    }, []);

    // Ask WordPress whether Bunny can play the linked video, again every 10 seconds while it encodes.
    useEffect(() => {
        setState('');
        if (type !== 'Video' || !url || uploading) {
            return;
        }

        let timer;
        let current = true;
        const check = () => apiFetch({ path: `/streekomroep/v1/fragments/${postId}/video?url=${encodeURIComponent(url)}` })
            .catch(() => ({ state: 'unknown' }))
            .then((response) => {
                if (!current) {
                    return;
                }
                setState(response.state);
                if (response.state === 'processing') {
                    timer = setTimeout(check, 10000);
                }
            });
        timer = setTimeout(check, 500);
        return () => {
            current = false;
            clearTimeout(timer);
        };
    }, [postId, type, url, uploading]);

    const upload = async (file) => {
        setError('');
        setProgress(0);
        // Saving now would store a link to a video without a file.
        lockPostSaving(LOCK);
        try {
            const ticket = await apiFetch({
                path: `/streekomroep/v1/fragments/${postId}/video`,
                method: 'POST',
                data: { title: title.trim() || file.name },
            });
            await uploadToBunny(file, ticket, setProgress);
            setMeta('fragment_url', ticket.url);
        } catch (e) {
            setError(`Uploaden mislukt: ${e.message || e}`);
        } finally {
            unlockPostSaving(LOCK);
            setProgress(null);
        }
    };

    return (
        <PluginDocumentSettingPanel name="zw-fragment" title="Bunny Media">
            <div style={{ display: 'grid', gap: '16px' }}>
                <RadioControl
                    label="Soort"
                    selected={type}
                    disabled={uploading}
                    options={[{ label: 'Video', value: 'Video' }, { label: 'Audio', value: 'Audio' }]}
                    onChange={(value) => setMeta('fragment_type', value)}
                />
                <TextControl
                    __next40pxDefaultSize
                    __nextHasNoMarginBottom
                    type="url"
                    label={type === 'Audio' ? 'Link naar het mp3-bestand' : 'Bunny-link (Direct Play URL)'}
                    value={url}
                    disabled={uploading}
                    onChange={(value) => setMeta('fragment_url', value)}
                />
                {type === 'Video' && canUpload && (uploading ? (
                    <p>
                        <progress max="100" value={progress} style={{ width: '100%' }} />
                        {progress}% geüpload. Houd dit venster open tot de upload klaar is.
                    </p>
                ) : (
                    <FormFileUpload
                        __next40pxDefaultSize
                        variant="secondary"
                        accept="video/*"
                        onChange={(event) => event.target.files[0] && upload(event.target.files[0])}
                    >
                        {url ? 'Andere video uploaden' : 'Video uploaden'}
                    </FormFileUpload>
                ))}
                {STATES[state] && <Notice status={state === 'processing' ? 'info' : 'warning'} isDismissible={false}>{STATES[state]}</Notice>}
                {error && <Notice status="error" isDismissible={false}>{error}</Notice>}
            </div>
        </PluginDocumentSettingPanel>
    );
}

registerPlugin('zw-fragment', { render: FragmentPanel });
