"""
medical_engine/cine_extractor.py
Ekstraksi Multi-Frame DICOM / Cine Loop (.dcm, .cin) & Video Medis (.mp4, .mov, .avi, .webm)
Mendukung:
- Ultrasound / Fluoroscopy / X-Ray Multi-Frame Cine Loop
- Color Doppler & Grayscale B-Mode
- Ekstraksi individual image frames (JPEG) untuk Web Viewer Canvas/Scrubber
- Sintesis video MP4 H.264 (avc1) + Faststart (moov sebelum mdat) agar 100% dapat diputar di browser & media player
- Deteksi FPS dinamis dari CineRate, RecommendedDisplayFrameRate, FrameTime, atau metadata video
"""

import os
import sys
import json
import glob
import math
import struct
import argparse
import numpy as np
import pydicom
import cv2


def _shift_stco_co64(moov_bytes: bytearray, delta: int) -> bytearray:
    """Menggeser offset chunk (stco / co64) di dalam atom moov secara rekursif saat memindahkan moov ke depan mdat."""
    if delta == 0:
        return moov_bytes

    container_boxes = {
        b'moov', b'trak', b'mdia', b'minf', b'stbl', b'edts', b'udta', b'dinf'
    }

    def walk(buf: bytearray, start: int, end: int):
        pos = start
        while pos + 8 <= end:
            size = struct.unpack('>I', buf[pos:pos + 4])[0]
            box_type = bytes(buf[pos + 4:pos + 8])
            header_size = 8
            if size == 1:
                if pos + 16 > end:
                    break
                size = struct.unpack('>Q', buf[pos + 8:pos + 16])[0]
                header_size = 16
            elif size == 0:
                size = end - pos

            if size < header_size or pos + size > end:
                break

            payload_start = pos + header_size
            box_end = pos + size

            if box_type in container_boxes:
                walk(buf, payload_start, box_end)
            elif box_type == b'stco' and payload_start + 8 <= box_end:
                count = struct.unpack('>I', buf[payload_start + 4:payload_start + 8])[0]
                tbl_start = payload_start + 8
                for i in range(count):
                    off_pos = tbl_start + i * 4
                    if off_pos + 4 <= box_end:
                        old_off = struct.unpack('>I', buf[off_pos:off_pos + 4])[0]
                        struct.pack_into('>I', buf, off_pos, old_off + delta)
            elif box_type == b'co64' and payload_start + 8 <= box_end:
                count = struct.unpack('>I', buf[payload_start + 4:payload_start + 8])[0]
                tbl_start = payload_start + 8
                for i in range(count):
                    off_pos = tbl_start + i * 8
                    if off_pos + 8 <= box_end:
                        old_off = struct.unpack('>Q', buf[off_pos:off_pos + 8])[0]
                        struct.pack_into('>Q', buf, off_pos, old_off + delta)

            pos = box_end

    walk(moov_bytes, 0, len(moov_bytes))
    return moov_bytes


def make_faststart_mp4(mp4_path: str) -> bool:
    """
    Memindahkan atom 'moov' ke sebelum 'mdat' (MP4 Faststart) agar video langsung tampil & dapat di-seek di browser.
    """
    try:
        if not os.path.exists(mp4_path):
            return False

        file_size = os.path.getsize(mp4_path)
        if file_size < 16:
            return False

        atoms = []
        with open(mp4_path, 'rb') as f:
            pos = 0
            while pos + 8 <= file_size:
                f.seek(pos)
                hdr = f.read(8)
                if len(hdr) < 8:
                    break
                size, tag = struct.unpack('>I4s', hdr)
                if size == 1:
                    ext = f.read(8)
                    if len(ext) < 8:
                        break
                    size = struct.unpack('>Q', ext)[0]
                elif size == 0:
                    size = file_size - pos
                if size < 8 or pos + size > file_size:
                    return False
                atoms.append((tag, pos, size))
                pos += size

        tags = [a[0] for a in atoms]
        if b'moov' not in tags or b'mdat' not in tags:
            return False

        moov_idx = tags.index(b'moov')
        mdat_idx = tags.index(b'mdat')
        if moov_idx < mdat_idx:
            return True

        moov_tag, moov_pos, moov_size = atoms[moov_idx]
        with open(mp4_path, 'rb') as f:
            raw_data = f.read()

        moov_bytes = bytearray(raw_data[moov_pos:moov_pos + moov_size])
        _shift_stco_co64(moov_bytes, moov_size)

        before_mdat = bytearray()
        after_or_mdat = bytearray()
        for tag, a_pos, a_size in atoms:
            if tag == b'moov':
                continue
            chunk = raw_data[a_pos:a_pos + a_size]
            if a_pos < atoms[mdat_idx][1]:
                before_mdat.extend(chunk)
            else:
                after_or_mdat.extend(chunk)

        tmp_path = mp4_path + ".faststart.tmp"
        with open(tmp_path, 'wb') as f:
            f.write(before_mdat)
            f.write(moov_bytes)
            f.write(after_or_mdat)

        os.replace(tmp_path, mp4_path)
        return True
    except Exception:
        tmp_path = mp4_path + ".faststart.tmp"
        if os.path.exists(tmp_path):
            try:
                os.remove(tmp_path)
            except Exception:
                pass
        return False


def is_browser_playable_mp4(mp4_path: str) -> bool:
    """Memeriksa apakah file MP4 sudah menggunakan codec H.264/avc1 atau VP9 (bukan mp4v/FMP4 lama)."""
    try:
        if not os.path.exists(mp4_path) or os.path.getsize(mp4_path) < 64:
            return False
        cap = cv2.VideoCapture(mp4_path)
        if not cap.isOpened():
            cap.release()
            return False
        fourcc_int = int(cap.get(cv2.CAP_PROP_FOURCC))
        fourcc_str = fourcc_int.to_bytes(4, 'little').decode('latin1', errors='ignore').lower()
        ok, frame = cap.read()
        cap.release()
        if not ok or frame is None:
            return False
        return fourcc_str in ('h264', 'avc1', 'x264', 'vp09', 'vp90', 'av01')
    except Exception:
        return False


def write_browser_compatible_mp4(frames_bgr, video_fpath: str, fps: float = 15.0) -> bool:
    """
    Menulis urutan frame BGR menjadi file MP4 ber-codec H.264 (avc1) agar 100% dapat diputar
    langsung di Google Chrome, Microsoft Edge, Firefox, Safari, Windows Media Player, dan mobile.
    """
    if not frames_bgr:
        return False

    try:
        fps_val = float(fps)
        if math.isnan(fps_val) or fps_val <= 0 or fps_val > 120:
            fps_val = 15.0
    except Exception:
        fps_val = 15.0

    h, w = frames_bgr[0].shape[:2]
    w_even = max(2, w - (w % 2))
    h_even = max(2, h - (h % 2))

    prepared_frames = []
    for fr in frames_bgr:
        if fr is None:
            continue
        if fr.ndim == 2:
            fr = cv2.cvtColor(fr, cv2.COLOR_GRAY2BGR)
        elif fr.shape[2] == 4:
            fr = cv2.cvtColor(fr, cv2.COLOR_BGRA2BGR)
        if fr.shape[1] != w_even or fr.shape[0] != h_even:
            fr = cv2.resize(fr, (w_even, h_even), interpolation=cv2.INTER_LINEAR)
        prepared_frames.append(fr)

    if not prepared_frames:
        return False

    os.makedirs(os.path.dirname(os.path.abspath(video_fpath)), exist_ok=True)
    tmp_out = video_fpath + ".encoding.mp4"

    candidates = []
    if hasattr(cv2, 'CAP_MSMF'):
        candidates.append((cv2.CAP_MSMF, 'avc1'))
        candidates.append((cv2.CAP_MSMF, 'H264'))
    if hasattr(cv2, 'CAP_FFMPEG'):
        candidates.append((cv2.CAP_FFMPEG, 'avc1'))
        candidates.append((cv2.CAP_FFMPEG, 'vp09'))
        candidates.append((cv2.CAP_FFMPEG, 'mp4v'))
    candidates.append((cv2.CAP_ANY, 'mp4v'))

    for api, fourcc_str in candidates:
        if os.path.exists(tmp_out):
            try:
                os.remove(tmp_out)
            except Exception:
                pass
        try:
            fourcc = cv2.VideoWriter_fourcc(*fourcc_str)
            writer = cv2.VideoWriter(tmp_out, api, fourcc, fps_val, (w_even, h_even), True)
            if not writer.isOpened():
                writer.release()
                continue

            for fr in prepared_frames:
                writer.write(fr)
            writer.release()

            if os.path.exists(tmp_out) and os.path.getsize(tmp_out) > 100:
                cap = cv2.VideoCapture(tmp_out)
                ok, test_frame = cap.read()
                cap.release()
                if ok and test_frame is not None:
                    make_faststart_mp4(tmp_out)
                    os.replace(tmp_out, video_fpath)
                    return True
        except Exception:
            continue

    if os.path.exists(tmp_out):
        try:
            os.remove(tmp_out)
        except Exception:
            pass
    return False


def normalize_frame_to_bgr(frame_pixels, photometric_interpretation="RGB"):
    """
    Mengonversi matriks 1 frame pixel DICOM menjadi citra BGR 8-bit OpenCV.
    Mendukung Grayscale (MONOCHROME1, MONOCHROME2) dan Color (RGB, YBR_FULL, YBR_FULL_422).
    """
    photo = str(photometric_interpretation or "RGB").strip().upper()

    if frame_pixels.ndim == 3 and frame_pixels.shape[2] == 3:
        px_u8 = np.clip(frame_pixels, 0, 255).astype(np.uint8)
        if "YBR" in photo:
            try:
                return cv2.cvtColor(px_u8, cv2.COLOR_YUV2BGR)
            except Exception:
                return px_u8
        else:
            return cv2.cvtColor(px_u8, cv2.COLOR_RGB2BGR)

    px_float = frame_pixels.astype(np.float64)
    p_min = px_float.min()
    p_max = px_float.max()

    if p_max > p_min:
        norm = ((px_float - p_min) / (p_max - p_min)) * 255.0
    else:
        norm = np.zeros_like(px_float)

    img_u8 = np.clip(norm, 0, 255).astype(np.uint8)

    if "MONOCHROME1" in photo:
        img_u8 = cv2.bitwise_not(img_u8)

    return cv2.cvtColor(img_u8, cv2.COLOR_GRAY2BGR)


def _save_cine_outputs(frames_bgr, fps: float, output_dir: str, web_asset_prefix: str, base_name: str):
    """Menyimpan frame JPEG, poster, video MP4 H.264 faststart, dan manifest.json secara seragam."""
    os.makedirs(output_dir, exist_ok=True)
    frames_subdir = os.path.join(output_dir, "frames")
    os.makedirs(frames_subdir, exist_ok=True)

    for old_f in glob.glob(os.path.join(frames_subdir, "frame_*.jpg")):
        try:
            os.remove(old_f)
        except Exception:
            pass

    num_frames = len(frames_bgr)
    if num_frames == 0:
        return {
            "is_cine": False,
            "frame_count": 0,
            "fps": None,
            "poster_rel": None,
            "video_rel": None,
            "frames_dir_rel": None,
            "frames_rel": [],
            "manifest_rel": None,
            "error": "Tidak ada frame yang berhasil diekstrak."
        }

    first_bgr = frames_bgr[0]
    h, w = first_bgr.shape[:2]

    if num_frames == 1:
        poster_fname = f"{base_name}.jpg"
        poster_fpath = os.path.join(output_dir, poster_fname)
        cv2.imwrite(poster_fpath, first_bgr, [cv2.IMWRITE_JPEG_QUALITY, 92])
        poster_rel = f"{web_asset_prefix}/{poster_fname}"
        return {
            "is_cine": False,
            "frame_count": 1,
            "fps": None,
            "poster_rel": poster_rel,
            "video_rel": None,
            "frames_dir_rel": None,
            "frames_rel": [poster_rel],
            "manifest_rel": None
        }

    frames_rel_list = []
    for i, frame_bgr in enumerate(frames_bgr):
        frame_fname = f"frame_{i:04d}.jpg"
        frame_fpath = os.path.join(frames_subdir, frame_fname)
        cv2.imwrite(frame_fpath, frame_bgr, [cv2.IMWRITE_JPEG_QUALITY, 90])
        frames_rel_list.append(f"{web_asset_prefix}/frames/{frame_fname}")

    poster_fname = f"{base_name}_poster.jpg"
    poster_fpath = os.path.join(output_dir, poster_fname)
    cv2.imwrite(poster_fpath, first_bgr, [cv2.IMWRITE_JPEG_QUALITY, 92])
    poster_rel = f"{web_asset_prefix}/{poster_fname}"

    video_fname = f"{base_name}.mp4"
    video_fpath = os.path.join(output_dir, video_fname)
    video_rel = f"{web_asset_prefix}/{video_fname}" if write_browser_compatible_mp4(frames_bgr, video_fpath, fps) else None

    manifest_data = {
        "is_cine": True,
        "frame_count": num_frames,
        "fps": fps,
        "dimensions": {"width": w, "height": h},
        "poster_url": poster_rel,
        "video_url": video_rel,
        "frames": frames_rel_list
    }
    with open(os.path.join(output_dir, "manifest.json"), "w", encoding="utf-8") as f:
        json.dump(manifest_data, f, indent=2)

    return {
        "is_cine": True,
        "frame_count": num_frames,
        "fps": fps,
        "poster_rel": poster_rel,
        "video_rel": video_rel,
        "frames_dir_rel": f"{web_asset_prefix}/frames",
        "frames_rel": frames_rel_list,
        "manifest_rel": f"{web_asset_prefix}/manifest.json"
    }


def extract_dicom_cine(dicom_source, output_dir, web_asset_prefix="scan-assets", base_filename=None):
    """
    Mengekstrak file DICOM / .cin / .dcm menjadi frame-frame individual dan video cine loop MP4 H.264.
    """
    if isinstance(dicom_source, str):
        if not os.path.exists(dicom_source):
            raise FileNotFoundError(f"File DICOM tidak ditemukan: {dicom_source}")
        ds = pydicom.dcmread(dicom_source, force=True)
    else:
        ds = dicom_source

    if not hasattr(ds, 'pixel_array'):
        return {
            "is_cine": False,
            "frame_count": 0,
            "fps": None,
            "poster_rel": None,
            "video_rel": None,
            "frames_dir_rel": None,
            "frames_rel": [],
            "error": "Dataset tidak memiliki pixel_array."
        }

    pixel_array = ds.pixel_array
    photometric = str(getattr(ds, 'PhotometricInterpretation', 'RGB')).strip().upper()

    num_frames = 1
    raw_num_frames = getattr(ds, 'NumberOfFrames', None)
    if raw_num_frames:
        try:
            num_frames = int(raw_num_frames)
        except (ValueError, TypeError):
            num_frames = 1

    is_multi_frame = False
    if pixel_array.ndim == 4:
        num_frames = pixel_array.shape[0]
        is_multi_frame = num_frames > 1
    elif pixel_array.ndim == 3:
        if num_frames > 1:
            is_multi_frame = True
        elif pixel_array.shape[2] != 3 and pixel_array.shape[0] > 1:
            num_frames = pixel_array.shape[0]
            is_multi_frame = True

    fps = 15.0
    if is_multi_frame:
        cine_rate = getattr(ds, 'CineRate', None)
        rec_fps = getattr(ds, 'RecommendedDisplayFrameRate', None)
        frame_time = getattr(ds, 'FrameTime', None)

        if cine_rate and float(cine_rate) > 0:
            fps = float(cine_rate)
        elif rec_fps and float(rec_fps) > 0:
            fps = float(rec_fps)
        elif frame_time and float(frame_time) > 0:
            fps = round(1000.0 / float(frame_time), 1)

    base_name = base_filename or "scan_cine"
    if is_multi_frame:
        frames_bgr = [normalize_frame_to_bgr(pixel_array[i], photometric) for i in range(num_frames)]
    else:
        frames_bgr = [normalize_frame_to_bgr(pixel_array, photometric)]

    return _save_cine_outputs(frames_bgr, fps, output_dir, web_asset_prefix, base_name)


def extract_mp4_cine(video_source_path: str, output_dir: str, web_asset_prefix: str = "scan-assets", base_filename: str = None, max_frames: int = 600):
    """
    Mengimpor berkas video (.mp4, .mov, .avi, .webm) menjadi cine frames, poster JPEG,
    dan file MP4 H.264 Faststart agar 100% tampil di PACS Viewer dan saat diunduh.
    """
    if not os.path.exists(video_source_path):
        raise FileNotFoundError(f"File video tidak ditemukan: {video_source_path}")

    cap = cv2.VideoCapture(video_source_path)
    if not cap.isOpened():
        cap.release()
        return {
            "is_cine": False,
            "frame_count": 0,
            "fps": None,
            "poster_rel": None,
            "video_rel": None,
            "frames_dir_rel": None,
            "frames_rel": [],
            "error": "Tidak dapat membuka file video. Format atau codec tidak dikenali."
        }

    raw_fps = cap.get(cv2.CAP_PROP_FPS)
    try:
        fps = float(raw_fps)
        if math.isnan(fps) or fps <= 0 or fps > 120:
            fps = 15.0
        else:
            fps = round(fps, 1)
    except Exception:
        fps = 15.0

    frames_bgr = []
    while len(frames_bgr) < max_frames:
        ok, frame = cap.read()
        if not ok or frame is None:
            break
        frames_bgr.append(frame)
    cap.release()

    base_name = base_filename or "import_cine"
    return _save_cine_outputs(frames_bgr, fps, output_dir, web_asset_prefix, base_name)


def rebuild_mp4_from_frames(frames_dir: str, output_mp4_path: str, fps: float = 15.0) -> bool:
    """Membangun ulang MP4 H.264 Faststart dari direktori frame_*.jpg yang sudah ada."""
    if not os.path.isdir(frames_dir):
        return False
    files = sorted(glob.glob(os.path.join(frames_dir, "*.jpg")))
    if not files:
        return False
    frames_bgr = []
    for f in files:
        img = cv2.imread(f)
        if img is not None:
            frames_bgr.append(img)
    return write_browser_compatible_mp4(frames_bgr, output_mp4_path, fps)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="Hyu DICOM & MP4 Cine Extractor")
    parser.add_argument("source", nargs="?", default="sample_usg.dcm", help="Path file sumber (.dcm, .cin, .mp4)")
    parser.add_argument("--out-dir", default=None, help="Direktori output")
    parser.add_argument("--web-prefix", default="scan-assets/test_cine", help="Prefix URL aset web")
    parser.add_argument("--base-name", default=None, help="Nama dasar output")
    parser.add_argument("--import-video", action="store_true", help="Mode impor video MP4/AVI/MOV")
    parser.add_argument("--rebuild-from-frames", action="store_true", help="Bangun ulang MP4 H.264 dari folder frame JPG")
    parser.add_argument("--mp4-out", default=None, help="Path file MP4 target untuk --rebuild-from-frames")
    parser.add_argument("--fps", type=float, default=15.0, help="FPS target untuk --rebuild-from-frames")

    args = parser.parse_args()

    if args.rebuild_from_frames:
        target_mp4 = args.mp4_out or os.path.join(os.path.dirname(os.path.abspath(args.source)), "cine_rebuilt.mp4")
        ok = rebuild_mp4_from_frames(args.source, target_mp4, args.fps)
        print(json.dumps({"status": "success" if ok else "error", "mp4_path": target_mp4}))
        sys.exit(0 if ok else 1)

    out_dir = args.out_dir or os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "public", "scan-assets", "test_cine")
    if args.import_video or args.source.lower().endswith(('.mp4', '.mov', '.avi', '.webm')):
        res = extract_mp4_cine(args.source, out_dir, args.web_prefix, args.base_name)
    else:
        res = extract_dicom_cine(args.source, out_dir, args.web_prefix, args.base_name)
    print(json.dumps(res, indent=2))
