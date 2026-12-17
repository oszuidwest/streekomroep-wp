import { Upload } from 'tus-js-client';

const { registerPlugin } = wp.plugins;
const { PluginDocumentSettingPanel, store: editorStore } = wp.editor;
const { Button, FormFileUpload, Notice, RadioControl, TextControl } = wp.components;
const { useDispatch, useSelect } = wp.data;
const { useEffect, useState } = wp.element;
const apiFetch = wp.apiFetch;

const STATES = {
    processing: 'Bunny verwerkt de video. De video, de duur en de uitgelichte afbeelding verschijnen vanzelf zodra Bunny klaar is. Wil je eerder publiceren? Kies dan zelf een uitgelichte afbeelding.',
    failed: 'Bunny kon deze video niet verwerken. Upload hem opnieuw.',
    unknown: 'De videostatus is niet beschikbaar. Controleer de Bunny-link of probeer het later opnieuw.',
};
const LOCK = 'zw-fragment-upload';

function uploadToBunny(file, ticket, onProgress) {
    return new Promise((resolve, reject) => {
        new Upload(file, {
            endpoint: 'https://video.bunnycdn.com/tusupload',
            retryDelays: [0, 3000, 10000, 30000, 60000],
            // Skip storing the fingerprint: each ticket targets a new video.
            storeFingerprintForResuming: false,
            headers: ticket.headers,
            metadata: { filetype: file.type, title: ticket.title },
            onProgress: (sent, total) => onProgress(Math.floor((sent / total) * 100)),
            onSuccess: resolve,
            onError: reject,
        }).start();
    });
}

function FragmentPanel() {
    const { postId, title, meta, canUpload } = useSelect((select) => ({
        postId: select(editorStore).getCurrentPostId(),
        title: select(editorStore).getEditedPostAttribute('title'),
        meta: select(editorStore).getEditedPostAttribute('meta'),
        canUpload: select('core').canUser('create', { kind: 'postType', name: 'attachment' }),
    }), []);
    const { editPost, lockPostSaving, unlockPostSaving } = useDispatch(editorStore);
    const [progress, setProgress] = useState(null);
    const [error, setError] = useState('');
    const [video, setVideo] = useState({});
    const [showLink, setShowLink] = useState(false);
    const type = meta?.fragment_type;
    const url = meta?.fragment_url ?? '';
    const uploading = progress !== null;
    const path = `/streekomroep/v1/fragments/${postId}/video`;
    // Editors who can upload see the link field on request.
    const linkVisible = type === 'Audio' || !canUpload || showLink;
    const setMeta = (key, value) => editPost({ meta: { [key]: value } });

    // Poll every 10 seconds while Bunny encodes, so the preview appears once it is ready.
    useEffect(() => {
        setVideo({});
        if (type !== 'Video' || !url || uploading) {
            return;
        }

        let timer = setTimeout(async function check() {
            const response = await apiFetch({ path: `${path}?url=${encodeURIComponent(url)}` }).catch(() => ({ state: 'unknown' }));
            if (timer === null) {
                return;
            }
            setVideo(response);
            if (response.state === 'processing') {
                timer = setTimeout(check, 10000);
            }
        }, 500);
        return () => {
            clearTimeout(timer);
            timer = null;
        };
    }, [path, type, url, uploading]);

    const upload = async (file) => {
        setError('');
        setProgress(0);
        // The link is set after the upload, so block saving until then.
        lockPostSaving(LOCK);
        try {
            const ticket = await apiFetch({
                path,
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
                {video.state === 'ready' && (
                    <video controls preload="metadata" poster={video.poster} style={{ width: '100%' }}>
                        {video.sources.map((source) => <source key={source.src} src={source.src} type={source.type} />)}
                    </video>
                )}
                {type === 'Audio' && url && <audio controls preload="none" src={url} style={{ width: '100%' }} />}
                {STATES[video.state] && <Notice status={video.state === 'processing' ? 'info' : 'warning'} isDismissible={false}>{STATES[video.state]}</Notice>}
                {type === 'Video' && canUpload && (uploading ? (
                    <p>
                        <progress max="100" value={progress} style={{ width: '100%' }} />
                        {progress}% geüpload. Houd dit venster open tot de upload klaar is.
                    </p>
                ) : (
                    <FormFileUpload
                        variant="secondary"
                        accept="video/*"
                        onChange={(event) => event.target.files[0] && upload(event.target.files[0])}
                    >
                        {url ? 'Andere video uploaden' : 'Video uploaden'}
                    </FormFileUpload>
                ))}
                {linkVisible ? (
                    <TextControl
                        type="url"
                        label={type === 'Audio' ? 'Link naar het mp3-bestand' : 'Bunny-link (Direct Play URL)'}
                        value={url}
                        disabled={uploading}
                        autoFocus={showLink}
                        onChange={(value) => setMeta('fragment_url', value)}
                    />
                ) : (
                    <Button variant="link" disabled={uploading} onClick={() => setShowLink(true)}>
                        {url ? 'Bunny-link bekijken of wijzigen' : 'Of plak een Bunny-link'}
                    </Button>
                )}
                {error && <Notice status="error" isDismissible={false}>{error}</Notice>}
            </div>
        </PluginDocumentSettingPanel>
    );
}

registerPlugin('zw-fragment', { render: FragmentPanel });
