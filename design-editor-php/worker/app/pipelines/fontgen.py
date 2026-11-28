"""AI Font Generator: lettering photo -> A-Z0-9 installable TTF."""
import os
import cv2
import numpy as np
from PIL import Image
from fontTools.fontBuilder import FontBuilder
from fontTools.pens.ttGlyphPen import TTGlyphPen

CHARS = [chr(c) for c in range(ord("A"), ord("Z") + 1)] + [str(d) for d in range(10)]
UPM, ASC, DESC = 1000, 800, -200


def _binarize(gray):
    g = cv2.GaussianBlur(gray, (3, 3), 0)
    _, bw = cv2.threshold(g, 0, 255, cv2.THRESH_BINARY_INV + cv2.THRESH_OTSU)
    if bw.mean() > 127:                                # ink should be the minority
        bw = 255 - bw
    return cv2.morphologyEx(bw, cv2.MORPH_OPEN, np.ones((2, 2), np.uint8))


def _detect(bw):
    """Connected components -> glyph boxes in reading order. Merges dots/pieces (i-style parts) by proximity."""
    n, _, stats, _ = cv2.connectedComponentsWithStats(bw)
    boxes = [tuple(stats[i, :4]) for i in range(1, n) if stats[i, 4] > bw.size * 0.0003]
    if not boxes:
        raise ValueError("No glyphs detected.")
    # group into rows by vertical centre
    boxes.sort(key=lambda b: b[1] + b[3] / 2)
    med_h = np.median([b[3] for b in boxes])
    rows, cur = [], [boxes[0]]
    for b in boxes[1:]:
        if abs((b[1] + b[3] / 2) - np.mean([c[1] + c[3] / 2 for c in cur])) < med_h * 0.6:
            cur.append(b)
        else:
            rows.append(cur); cur = [b]
    rows.append(cur)
    ordered = [b for r in rows for b in sorted(r, key=lambda b: b[0])]
    return ordered


def _merge_to_36(boxes):
    """If we found more pieces than 36 (e.g. B has no splits but stray specks do), drop the smallest."""
    if len(boxes) > 36:
        keep = sorted(boxes, key=lambda b: -b[2] * b[3])[:36]
        boxes = [b for b in boxes if b in keep]
    return boxes


def _glyph(bw, box, scale_h):
    x, y, w, h = box
    crop = bw[y:y + h, x:x + w]
    crop = cv2.copyMakeBorder(crop, 2, 2, 2, 2, cv2.BORDER_CONSTANT, value=0)
    cnts, hier = cv2.findContours(crop, cv2.RETR_CCOMP, cv2.CHAIN_APPROX_NONE)
    pen = TTGlyphPen(None)
    k = (ASC / scale_h)                                # same scale for every glyph keeps proportions
    for i, c in enumerate(cnts):
        if cv2.contourArea(c) < 8:
            continue
        eps = max(0.6, 0.0035 * cv2.arcLength(c, True))
        pts = cv2.approxPolyDP(c, eps, True).reshape(-1, 2).astype(float)
        pts[:, 0] = (pts[:, 0] - 2) * k
        pts[:, 1] = (h + 2 - pts[:, 1]) * k + (0)      # flip Y; baseline = bottom of box
        area = 0.5 * np.sum(pts[:, 0] * np.roll(pts[:, 1], -1) - np.roll(pts[:, 0], -1) * pts[:, 1])
        hole = hier[0][i][3] != -1
        want_cw = not hole                              # TrueType: outer clockwise, holes counter-clockwise
        if (area < 0) != want_cw:
            pts = pts[::-1]
        pen.moveTo(tuple(map(round, pts[0])))
        for p in pts[1:]:
            pen.lineTo(tuple(map(round, p)))
        pen.closePath()
    return pen.glyph(), round(w * k)


def generate_font(out_dir, input_path, params, rel):
    gray = cv2.imread(input_path, cv2.IMREAD_GRAYSCALE)
    if gray is None:
        raise ValueError("Unreadable image.")
    bw = _binarize(gray)
    boxes = _merge_to_36(_detect(bw))
    if len(boxes) != 36:
        raise ValueError(
            f"Found {len(boxes)} glyphs but need 36 (A–Z then 0–9, left-to-right, top-to-bottom). "
            "Use a clean photo, one character per blob, evenly lit.")
    cap_h = float(np.median([b[3] for b in boxes]))
    glyphs, adv = {".notdef": TTGlyphPen(None).glyph()}, {".notdef": (500, 0)}
    order = [".notdef"]
    for ch, box in zip(CHARS, boxes):
        name = ch if ch.isalpha() else f"uni{ord(ch):04X}"
        g, w = _glyph(bw, box, cap_h)
        glyphs[name] = g
        adv[name] = (w + 80, 40)
        order.append(name)
    fam = (params.get("family") or "MyFont")[:40]
    fb = FontBuilder(UPM, isTTF=True)
    fb.setupGlyphOrder(order)
    fb.setupCharacterMap({ord(c): (c if c.isalpha() else f"uni{ord(c):04X}") for c in CHARS})
    fb.setupGlyf(glyphs)
    fb.setupHorizontalMetrics(adv)
    fb.setupHorizontalHeader(ascent=ASC, descent=DESC)
    fb.setupNameTable({"familyName": fam, "styleName": "Regular"})
    fb.setupOS2(sTypoAscender=ASC, sTypoDescender=DESC, usWinAscent=ASC, usWinDescent=-DESC)
    fb.setupPost()
    path = os.path.join(out_dir, f"{fam}.ttf")
    fb.save(path)
    return {"files": [{"name": os.path.basename(path), "path": rel(path), "kind": "font"}], "meta": {"glyphs": 36}}
