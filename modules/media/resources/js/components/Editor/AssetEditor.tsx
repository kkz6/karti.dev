import type { MediaAsset } from '@media/types/media';
import { Alert, AlertDescription } from '@shared/components/ui/alert';
import { Button } from '@shared/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@shared/components/ui/dialog';
import { Input } from '@shared/components/ui/input';
import { Label } from '@shared/components/ui/label';
import { Textarea } from '@shared/components/ui/textarea';
import axios from 'axios';
import { Download, ExternalLink, Save, Trash2, X } from 'lucide-react';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AssetDeleter } from '../Browser/AssetDeleter';
import { FileIcon } from '../Icons';
import { ActionButton, LoadingGraphic } from '../UI';
import { AssetImagePreview } from '../UI/AssetImagePreview';
import { FocalPointEditor } from './FocalPointEditor';
import { PhotoDetails } from './PhotoDetails';

// Cropper registers custom elements and needs a browser DOM.
const ImageEditor = React.lazy(() => import('./ImageEditor').then(({ ImageEditor }) => ({ default: ImageEditor })));

interface AssetEditorProps {
    assetId: string | null;
    isOpen: boolean;
    onClose: () => void;
    onSaved?: (asset: MediaAsset) => void;
    onDeleted?: (assetId: string) => void;
    allowDeleting?: boolean;
}

interface AssetEditorData extends MediaAsset {
    preview?: string;
    is_previewable?: boolean;
    width?: number;
    height?: number;
    last_modified_relative?: string;
}

export const AssetEditor: React.FC<AssetEditorProps> = ({ assetId, isOpen, onClose, onSaved, onDeleted, allowDeleting = false }) => {
    const dialogRef = useRef<HTMLDivElement>(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [asset, setAsset] = useState<AssetEditorData | null>(null);
    const [title, setTitle] = useState('');
    const [altText, setAltText] = useState('');
    const [credit, setCredit] = useState('');
    const [caption, setCaption] = useState('');
    const [focus, setFocus] = useState<string | null>(null);
    const [showFocalPointEditor, setShowFocalPointEditor] = useState(false);
    const [showImageEditor, setShowImageEditor] = useState(false);
    const [showAssetDeleter, setShowAssetDeleter] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);

    const isImage = asset?.is_image || false;

    useEffect(() => {
        if (!isOpen || !asset?.id || asset.photo_metadata?.status !== 'pending') return;

        const id = asset.id;
        const controller = new AbortController();
        let timer: ReturnType<typeof setTimeout>;
        const refreshMetadata = async () => {
            try {
                const response = await axios.get(route('media.show', id), {
                    params: { metadata_only: true },
                    signal: controller.signal,
                });
                const updated = response.data.data as MediaAsset;
                if (controller.signal.aborted) return;
                // Only refresh read-only details, never overwrite unsaved title/caption edits.
                setAsset((current) =>
                    current?.id === id
                        ? {
                              ...current,
                              dimensions: updated.dimensions,
                              photo_metadata: updated.photo_metadata,
                          }
                        : current,
                );
                if (updated.photo_metadata?.status === 'pending') timer = setTimeout(refreshMetadata, 3000);
            } catch {
                if (!controller.signal.aborted) timer = setTimeout(refreshMetadata, 10000);
            }
        };
        timer = setTimeout(refreshMetadata, 3000);
        return () => {
            controller.abort();
            clearTimeout(timer);
        };
    }, [isOpen, asset?.id, asset?.photo_metadata?.status]);

    const loadAsset = useCallback(async () => {
        if (!assetId) return;

        setLoading(true);
        try {
            const response = await axios.get(route('media.show', assetId));
            const assetData = response.data.data;

            // The DTO already provides all necessary computed properties
            setAsset(assetData);
            setTitle(assetData.title || assetData.filename);
            setAltText(assetData.alt || '');
            setCredit(assetData.credit || '');
            setCaption(assetData.caption || '');
            setFocus(assetData.focus || null);
            setErrors([]);
        } catch (error) {
            console.error('Error loading asset:', error);
            setErrors(['Failed to load asset']);
        } finally {
            setLoading(false);
        }
    }, [assetId]);

    useEffect(() => {
        if (isOpen && assetId) {
            void loadAsset();
        }
    }, [isOpen, assetId, loadAsset]);

    const handleSave = async () => {
        if (!asset || !assetId) return;

        setSaving(true);
        try {
            const response = await axios.patch(route('media.update', assetId), {
                disk: asset.disk,
                path: asset.directory,
                title,
                alt: altText,
                credit,
                caption,
                focus,
            });

            if (onSaved) {
                onSaved(response.data.asset);
            }

            // Show success message
            const event = new CustomEvent('toast', {
                detail: { type: 'success', message: 'Asset saved successfully' },
            });
            window.dispatchEvent(event);

            onClose();
        } catch (error) {
            console.error('Error saving asset:', error);
            setErrors([(axios.isAxiosError<{ message?: string }>(error) && error.response?.data?.message) || 'Error saving asset']);

            // Show error toast
            const event = new CustomEvent('toast', {
                detail: { type: 'error', message: 'Error saving asset' },
            });
            window.dispatchEvent(event);
        } finally {
            setSaving(false);
        }
    };

    const handleDeleteClick = () => {
        setShowAssetDeleter(true);
    };

    const handleAssetDeleted = (deletedAssetIds: string[]) => {
        if (onDeleted && deletedAssetIds.length > 0) {
            onDeleted(deletedAssetIds[0]);
        }

        // Show success message
        const event = new CustomEvent('toast', {
            detail: { type: 'success', message: 'Asset deleted successfully' },
        });
        window.dispatchEvent(event);

        onClose();
    };

    const handleAssetDeleterClosed = () => {
        setShowAssetDeleter(false);
    };

    const handleDownload = () => {
        if (asset?.url) {
            const link = document.createElement('a');
            link.href = asset.url;
            link.download = asset.filename;
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }
    };

    const handleOpen = () => {
        if (asset?.url) {
            window.open(asset.url, '_blank');
        }
    };

    const formatFileSize = (bytes: number) => {
        if (bytes === 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    };

    if (!isOpen) return null;

    return (
        <Dialog open={isOpen} onOpenChange={onClose}>
            <DialogContent
                ref={dialogRef}
                tabIndex={-1}
                aria-describedby={undefined}
                onOpenAutoFocus={(event) => {
                    // Keep focus inside the modal without opening a toolbar tooltip during asset loading.
                    event.preventDefault();
                    dialogRef.current?.focus({ preventScroll: true });
                }}
                className="flex max-h-[90vh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl md:max-w-4xl lg:max-w-5xl"
            >
                {/* Sticky Header */}
                <div className="bg-background sticky top-0 z-10 border-b">
                    <div className="flex items-center justify-between px-6 py-4">
                        <div className="flex items-center gap-3">
                            {asset && <FileIcon extension={asset.extension} className="h-6 w-6" />}
                            <div className="flex flex-col">
                                <DialogTitle className="text-base font-semibold">{asset?.filename || 'Asset Editor'}</DialogTitle>
                                {asset && (
                                    <span className="text-muted-foreground text-xs">
                                        {asset.path} · {formatFileSize(asset.size)}
                                        {isImage && asset.dimensions && ` · ${asset.dimensions.width}×${asset.dimensions.height}`}
                                    </span>
                                )}
                            </div>
                        </div>
                        <div className="flex items-center gap-2">
                            {asset && (
                                <>
                                    <ActionButton action={handleOpen} icon={ExternalLink} tooltip="Open in new tab" />
                                    <ActionButton action={handleDownload} icon={Download} tooltip="Download" />
                                    {allowDeleting && (
                                        <ActionButton action={handleDeleteClick} icon={Trash2} tooltip="Delete" variant="destructive" />
                                    )}
                                </>
                            )}
                            <ActionButton action={onClose} icon={X} tooltip="Close" />
                        </div>
                    </div>
                </div>

                {/* Scrollable Content */}
                <div className="flex-1 overflow-y-auto px-6 py-4">
                    {loading && (
                        <div role="status" aria-label="Loading asset details" className="space-y-6">
                            <div aria-hidden="true" className="bg-muted/50 h-64 rounded-md motion-safe:animate-pulse sm:h-96" />
                            <div aria-hidden="true" className="space-y-3 motion-safe:animate-pulse">
                                <div className="bg-muted h-3 w-20 rounded" />
                                <div className="bg-muted/60 h-9 rounded-md" />
                                <div className="bg-muted h-3 w-28 rounded" />
                                <div className="bg-muted/60 h-20 rounded-md" />
                            </div>
                            <span className="sr-only">Loading asset details…</span>
                        </div>
                    )}

                    {saving && (
                        <div className="flex items-center justify-center py-8">
                            <LoadingGraphic text="Saving..." />
                        </div>
                    )}

                    {errors.length > 0 && (
                        <Alert className="mb-4">
                            <AlertDescription>
                                {errors.map((error, index) => (
                                    <div key={index}>{error}</div>
                                ))}
                            </AlertDescription>
                        </Alert>
                    )}

                    {!loading && !saving && asset && (
                        <div className="space-y-6">
                            {/* Preview */}
                            <div className="space-y-4">
                                {isImage && (
                                    <AssetImagePreview
                                        src={asset.preview || asset.url}
                                        alt={asset.title || asset.filename}
                                        fit="contain"
                                        eager
                                        className="h-64 rounded-md sm:h-96"
                                    />
                                )}

                                {asset.is_audio && (
                                    <div className="flex justify-center">
                                        <audio src={asset.url} controls preload="auto" className="w-full max-w-md" />
                                    </div>
                                )}

                                {asset.is_video && (
                                    <div className="flex justify-center">
                                        <video src={asset.url} controls className="w-full max-w-2xl rounded-lg" />
                                    </div>
                                )}

                                {asset.extension === 'pdf' && (
                                    <div className="h-96">
                                        <object data={asset.url} type="application/pdf" width="100%" height="100%" className="rounded-lg border">
                                            <p>
                                                PDF cannot be displayed.{' '}
                                                <a href={asset.url} target="_blank" rel="noopener noreferrer">
                                                    Download PDF
                                                </a>
                                            </p>
                                        </object>
                                    </div>
                                )}
                            </div>

                            {isImage && <PhotoDetails asset={asset} />}

                            {/* Edit Form */}
                            <div className="space-y-4">
                                <div>
                                    <Label htmlFor="title">Title</Label>
                                    <Input id="title" value={title} onChange={(e) => setTitle(e.target.value)} placeholder="Asset title" />
                                </div>

                                <div>
                                    <Label htmlFor="credit">Credit</Label>
                                    <Input
                                        id="credit"
                                        value={credit}
                                        onChange={(e) => setCredit(e.target.value)}
                                        placeholder="Photo credit or attribution"
                                    />
                                </div>

                                <div>
                                    <Label htmlFor="caption">Caption</Label>
                                    <Textarea
                                        id="caption"
                                        value={caption}
                                        onChange={(e) => setCaption(e.target.value)}
                                        placeholder="Caption or description"
                                        rows={3}
                                    />
                                </div>

                                {isImage && (
                                    <>
                                        <div>
                                            <Label htmlFor="altText">Alt Text</Label>
                                            <Textarea
                                                id="altText"
                                                value={altText}
                                                onChange={(e) => setAltText(e.target.value)}
                                                placeholder="Alternative text for accessibility"
                                                rows={3}
                                            />
                                        </div>

                                        <div>
                                            <Label>Focal Point</Label>
                                            <div className="flex items-center justify-between">
                                                <span className="text-sm text-gray-600 dark:text-gray-400">
                                                    {focus ? `${focus.replace('-', '%, ')}%` : 'Not set (default: 50%, 50%)'}
                                                </span>
                                                <Button type="button" variant="outline" size="sm" onClick={() => setShowFocalPointEditor(true)}>
                                                    Edit Focal Point
                                                </Button>
                                            </div>
                                            <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">Set the focal point for image cropping</p>
                                        </div>

                                        <div>
                                            <Label>Image Editor</Label>
                                            <div className="flex items-center justify-between">
                                                <span className="text-sm text-gray-600 dark:text-gray-400">
                                                    Edit, crop, rotate and apply filters to your image
                                                </span>
                                                <Button type="button" variant="outline" size="sm" onClick={() => setShowImageEditor(true)}>
                                                    Edit Image
                                                </Button>
                                            </div>
                                            <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                                Advanced image editing with cropping, filters and effects
                                            </p>
                                        </div>
                                    </>
                                )}
                            </div>
                        </div>
                    )}
                </div>

                {/* Sticky Footer */}
                <div className="bg-background sticky bottom-0 z-10 border-t px-6 py-4">
                    <div className="flex justify-end gap-2">
                        <Button variant="outline" onClick={onClose}>
                            Cancel
                        </Button>
                        {!loading && asset && (
                            <Button onClick={handleSave} disabled={saving} className="flex items-center gap-2">
                                <Save className="h-4 w-4" />
                                {saving ? 'Saving...' : 'Save'}
                            </Button>
                        )}
                    </div>
                </div>
            </DialogContent>

            {/* Focal Point Editor */}
            {asset && isImage && (
                <FocalPointEditor
                    isOpen={showFocalPointEditor}
                    image={asset.url}
                    initialFocus={focus || undefined}
                    onSelect={(newFocus) => {
                        setFocus(newFocus);
                        setShowFocalPointEditor(false);
                    }}
                    onClose={() => setShowFocalPointEditor(false)}
                />
            )}

            {/* Image Editor */}
            {showImageEditor && asset && isImage && (
                <React.Suspense fallback={null}>
                    <ImageEditor
                        asset={asset}
                        isOpen={showImageEditor}
                        onClose={() => setShowImageEditor(false)}
                        onSaved={(updatedAsset) => {
                            // Update the asset in the editor but DON'T close the ImageEditor
                            // Let the ImageEditor handle its own state (reload with the saved image)
                            setAsset(updatedAsset);
                            if (onSaved) onSaved(updatedAsset);
                        }}
                    />
                </React.Suspense>
            )}

            {/* Asset Deleter */}
            {showAssetDeleter && asset && (
                <AssetDeleter
                    assets={[asset as MediaAsset]}
                    isOpen={showAssetDeleter}
                    onDeleted={handleAssetDeleted}
                    onClosed={handleAssetDeleterClosed}
                />
            )}
        </Dialog>
    );
};
