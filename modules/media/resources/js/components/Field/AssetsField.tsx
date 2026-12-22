import { Button } from '@shared/components/ui/button';
import { FormControl, FormItem, FormLabel, FormMessage } from '@shared/components/ui/form';
import { cn } from '@shared/lib/utils';
import { FolderOpen, Upload, X } from 'lucide-react';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { MediaService } from '../../services/MediaService';
import { AssetFieldProps, AssetUpload, DisplayMode } from '../../types/asset-field';
import { MediaAsset } from '../../types/media';
import { Selector } from '../UI/Selector';
import { Uploader, UploaderRef } from '../Upload/Uploader';
import { Uploads } from '../Upload/Uploads';
import { AssetDropOverlay } from './AssetDropOverlay';
import { AssetFieldLoading } from './AssetFieldLoading';
import { AssetFieldRow } from './AssetFieldRow';
import { AssetFieldTile } from './AssetFieldTile';

export function AssetsField({ name, data = [], config = {}, required = false, readOnly = false, onChange, onError }: AssetFieldProps<MediaAsset>) {
    const rootRef = useRef<HTMLDivElement>(null);
    const assetContainerRef = useRef<HTMLDivElement | HTMLTableSectionElement>(null);
    const uploaderRef = useRef<UploaderRef>(null);

    const [assets, setAssets] = useState<MediaAsset[]>([]);
    const [uploads, setUploads] = useState<AssetUpload[]>([]);
    const [loading, setLoading] = useState(true);
    const [showSelector, setShowSelector] = useState(false);
    const [draggingFile, setDraggingFile] = useState(false);
    const displayMode: DisplayMode = config.mode || 'grid';

    // Configuration computed values
    const container = config.container;
    const folder = config.folder || '/';
    const containerSpecified = !!config.container;
    const restrictNavigation = config.restrict || false;
    const maxFiles = config.max_files || 0;
    const maxFilesReached = maxFiles > 0 && assets.length >= maxFiles;
    const soloAsset = maxFiles === 1;
    const expanded = assets.length > 0;
    const canEdit = config.canEdit ?? true;

    useEffect(() => {
        if (data.every((asset): asset is MediaAsset => typeof asset === 'object' && 'url' in asset)) {
            setAssets(data);
            setLoading(false);
            return;
        }
        let active = true;
        setLoading(true);
        const ids = data.map((asset) => (typeof asset === 'object' ? asset.id : asset));
        new MediaService()
            .getAssetsByIds(ids)
            .then((loaded) => {
                if (active) setAssets(loaded);
            })
            .catch(() => {
                if (active) onError?.('Unable to load assets');
            })
            .finally(() => {
                if (active) setLoading(false);
            });
        return () => {
            active = false;
        };
    }, [data, onError]);

    const changeAssets = useCallback(
        (next: MediaAsset[]) => {
            setAssets(next);
            onChange(next);
        },
        [onChange],
    );

    // Drag & drop handlers
    const handleDragOver = useCallback(
        (e: React.DragEvent) => {
            if (!e.dataTransfer.types.includes('Files') || readOnly || showSelector || !containerSpecified) return;
            e.preventDefault();
            setDraggingFile(true);
        },
        [readOnly, showSelector, containerSpecified],
    );

    const handleDragLeave = useCallback((e: React.DragEvent) => {
        e.preventDefault();
        if (e.relatedTarget instanceof Node && e.currentTarget.contains(e.relatedTarget)) return;
        setDraggingFile(false);
    }, []);

    const handleDrop = useCallback(
        (e: React.DragEvent) => {
            e.preventDefault();
            setDraggingFile(false);

            if (readOnly || showSelector || !containerSpecified) return;

            const files = e.dataTransfer.files;
            if (files.length > 0 && uploaderRef.current) {
                Array.from(files).forEach((file) => {
                    uploaderRef.current?.upload(file);
                });
            }
        },
        [readOnly, showSelector, containerSpecified],
    );

    // Asset management handlers
    const handleAssetRemove = useCallback(
        (asset: MediaAsset) => {
            changeAssets(assets.filter((a) => a.id !== asset.id));
        },
        [assets, changeAssets],
    );

    const handleAssetEdit = useCallback((asset: MediaAsset) => {
        // TODO: Implement asset editing modal
        console.log('Edit asset:', asset);
    }, []);

    // Selector handlers
    const openSelector = useCallback(() => {
        setShowSelector(true);
    }, []);

    const closeSelector = useCallback(() => {
        setShowSelector(false);
    }, []);

    const handleAssetsSelected = useCallback(
        async (selections: string[]) => {
            try {
                changeAssets(selections.length ? await new MediaService().getAssetsByIds(selections) : []);
                closeSelector();
            } catch {
                onError?.('Unable to load the selected assets');
            }
        },
        [changeAssets, closeSelector, onError],
    );

    // Upload handlers
    const handleUploadFile = useCallback(() => {
        uploaderRef.current?.browse();
    }, []);

    const handleUploadComplete = useCallback(
        (asset: MediaAsset) => {
            changeAssets([...assets, asset]);
        },
        [assets, changeAssets],
    );

    const handleUploadsUpdated = useCallback((newUploads: AssetUpload[]) => {
        setUploads(newUploads);
    }, []);

    const clearUpload = useCallback((uploadId: string) => {
        uploaderRef.current?.clear(uploadId);
    }, []);

    const handleUploadError = useCallback(
        (error: string) => {
            onError?.(error);
        },
        [onError],
    );

    return (
        <FormItem>
            <FormLabel>
                {name}
                {required && <span className="ml-1 text-red-500">*</span>}
            </FormLabel>
            <FormControl>
                <div
                    ref={rootRef}
                    className={cn('assets-fieldtype border-input bg-background relative isolate rounded-lg border', {
                        'max-files-reached': maxFilesReached,
                        empty: !assets.length,
                        solo: soloAsset,
                    })}
                    onDragOver={handleDragOver}
                    onDragLeave={handleDragLeave}
                    onDrop={handleDrop}
                >
                    {loading && <AssetFieldLoading />}

                    {/* Drag notification */}
                    {containerSpecified && draggingFile && !showSelector && !readOnly && <AssetDropOverlay />}

                    {!loading && (
                        <>
                            {/* Upload controls */}
                            {!maxFilesReached && (
                                <div className={cn('manage-assets border-border p-4', assets.length > 0 && 'border-b')}>
                                    {!containerSpecified ? (
                                        <div className="flex items-center text-yellow-600">
                                            <X className="mr-2 h-4 w-4" />
                                            No asset container specified
                                        </div>
                                    ) : (
                                        <div className="flex items-center gap-2">
                                            <Button type="button" variant="outline" onClick={openSelector} disabled={readOnly}>
                                                <FolderOpen className="mr-2 h-4 w-4" />
                                                Browse assets
                                            </Button>
                                            <Button type="button" variant="outline" onClick={handleUploadFile} disabled={readOnly}>
                                                <Upload className="mr-2 h-4 w-4" />
                                                Upload
                                            </Button>
                                            <span className="text-muted-foreground text-sm">or drag and drop files</span>
                                        </div>
                                    )}
                                </div>
                            )}

                            {/* Uploader component */}
                            {containerSpecified && !showSelector && (
                                <Uploader
                                    ref={uploaderRef}
                                    container={container}
                                    path={folder}
                                    onUploadComplete={handleUploadComplete}
                                    onUpdated={handleUploadsUpdated}
                                    onError={handleUploadError}
                                />
                            )}

                            {/* Upload progress */}
                            {uploads.length > 0 && <Uploads uploads={uploads} onClearUpload={clearUpload} />}

                            {/* Asset display */}
                            {expanded && !soloAsset && (
                                <>
                                    {displayMode === 'grid' ? (
                                        <div
                                            ref={assetContainerRef as React.RefObject<HTMLDivElement>}
                                            className="asset-grid-listing grid grid-cols-2 gap-4 p-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6"
                                        >
                                            {assets.map((asset) => (
                                                <AssetFieldTile
                                                    key={asset.id}
                                                    asset={asset}
                                                    data-id={asset.id}
                                                    readOnly={readOnly}
                                                    canEdit={canEdit}
                                                    onEdit={handleAssetEdit}
                                                    onRemove={handleAssetRemove}
                                                />
                                            ))}
                                        </div>
                                    ) : (
                                        <div className="asset-table-listing">
                                            <table className="w-full">
                                                <tbody ref={assetContainerRef as React.RefObject<HTMLTableSectionElement>}>
                                                    {assets.map((asset) => (
                                                        <AssetFieldRow
                                                            key={asset.id}
                                                            asset={asset}
                                                            data-id={asset.id}
                                                            readOnly={readOnly}
                                                            canEdit={canEdit}
                                                            onEdit={handleAssetEdit}
                                                            onRemove={handleAssetRemove}
                                                        />
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    )}
                                </>
                            )}

                            {/* Solo asset display */}
                            {expanded && soloAsset && (
                                <div className="asset-solo-container p-4">
                                    {assets.map((asset) => (
                                        <AssetFieldTile
                                            key={asset.id}
                                            asset={asset}
                                            readOnly={readOnly}
                                            canEdit={canEdit}
                                            onEdit={handleAssetEdit}
                                            onRemove={handleAssetRemove}
                                        />
                                    ))}
                                </div>
                            )}
                        </>
                    )}

                    {/* Asset selector modal */}
                    {showSelector && (
                        <Selector
                            container={container}
                            folder={folder}
                            restrictNavigation={restrictNavigation}
                            selected={assets.map((a) => a.id)}
                            maxFiles={maxFiles}
                            canEdit={canEdit}
                            onSelected={handleAssetsSelected}
                            onClosed={closeSelector}
                        />
                    )}
                </div>
            </FormControl>
            <FormMessage />
        </FormItem>
    );
}
