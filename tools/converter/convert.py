"""NULL schematic converter: MCEdit .schematic -> 0.14.3-safe paste JSON + report.

Usage: python3 convert.py input.schematic output.json report.md [name]
Spec (Part 4): read schematic, inspect block IDs, map unsupported blocks to
legacy alternatives, preserve dimensions/positions, flag unsupported tile
entities, generate a conversion report, keep invalid IDs out of production.
"""
import sys, os, json, collections
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import nbttool

# PE 0.14.3 supported block IDs (Java numbering shared for these).
# Anything NOT in this set must be substituted before it may enter the world.
SUPPORTED = set([
    0,1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,
    27,28,29,30,31,32,33,35,37,38,39,40,41,42,43,44,45,46,47,48,49,50,51,52,
    53,54,55,56,57,58,59,60,61,62,63,64,65,66,67,68,69,70,71,72,73,74,75,76,
    77,78,79,80,81,82,83,84,85,86,87,88,89,90,91,92,93,94,95,96,97,98,99,100,
    101,102,103,104,105,106,107,108,109,110,111,112,114,115,116,117,118,120,
    121,122,123,124,125,126,127,128,129,130,131,132,133,134,135,136,137,138,
    139,140,141,142,143,144,145,146,147,148,149,150,151,152,153,154,155,156,
    158,159,160,161,162,163,164,165,166,167,168,169,170,171,172,173,174,175,
    243,  # podzol
])
# NOTE: 165 slime, 168/169 prismarine/sea-lantern, 176 banner etc. do NOT
# exist in PE 0.14.3 - they are removed from SUPPORTED below via UNSUPPORTED.
UNSUPPORTED_OVERRIDE = {165, 168, 169, 176, 177, 179, 180, 181, 183, 184, 185,
                        186, 187, 188, 189, 190, 191, 192, 193, 194, 195, 196,
                        197, 198, 199, 200, 201, 202, 203, 204, 205, 206, 207,
                        208, 209, 210, 211, 212, 213, 214, 215, 216, 217, 218,
                        251, 252, 255}
SUPPORTED -= UNSUPPORTED_OVERRIDE

# Themed substitutes for common unsupported IDs (id, keep-meta?).
SUBSTITUTE = {
    165: (35, 5),    # slime block -> green wool
    168: (98, 0),    # prismarine -> stone bricks
    169: (89, 0),    # sea lantern -> glowstone
    176: (35, 15),   # standing banner -> black wool
    177: (35, 15),   # wall banner -> black wool
    179: (24, 0),    # red sandstone -> sandstone
    180: (53, 0),    # red sandstone stairs -> oak stairs... visually sandstone stairs n/a
    181: (43, 1),    # double red sandstone slab -> double sandstone slab
    182: (44, 1),    # red sandstone slab -> sandstone slab
    183: (85, 0),    # spruce fence gate-ish -> fence
    184: (85, 0), 185: (85, 0), 186: (85, 0), 187: (85, 0), 188: (85, 0),
    189: (85, 0), 190: (85, 0), 191: (85, 0), 192: (85, 0),
    193: (64, 0), 194: (64, 0), 195: (64, 0), 196: (64, 0), 197: (64, 0),
    198: (20, 0),    # end rod -> glass
    199: (35, 2),    # chorus plant -> magenta wool
    201: (155, 0),   # purpur -> quartz
    202: (155, 2),   # purpur pillar -> pillar quartz
    203: (156, 0),   # purpur stairs -> quartz stairs
    204: (43, 7),    # purpur double slab -> quartz double slab
    205: (44, 7),    # purpur slab -> quartz slab
    206: (20, 0),    # end glass -> glass
    208: (43, 0),    # grass path -> double stone slab... approximate
    209: (49, 0),    # end gateway -> obsidian
    210: (137, 0),   # repeating command block -> command block
    211: (137, 0),   # chain command block -> command block
    213: (20, 0),    # magma... actually 213 is magma in 1.10+ -> netherrack
    214: (87, 0),    # nether wart block -> netherrack
    215: (87, 0),    # red nether brick -> netherrack
    216: (20, 0),    # bone block -> glass? better: quartz
    217: (0, 0),     # structure void -> air
    251: (159, 0),   # concrete -> stained clay (meta kept separately)
    252: (35, 0),    # concrete powder -> wool
    255: (20, 0),    # structure block -> glass
}
SUBSTITUTE[213] = (87, 0)
SUBSTITUTE[216] = (155, 0)

FALLBACK = (98, 0)  # stone bricks for anything unmapped

def main():
    src, out_json, out_report = sys.argv[1], sys.argv[2], sys.argv[3]
    name = sys.argv[4] if len(sys.argv) > 4 else os.path.basename(src)
    root = nbttool.load(src)
    w, h, l = root["Width"], root["Height"], root["Length"]
    blocks = root["Blocks"]
    data = root.get("Data", b"\x00" * len(blocks))
    add = root.get("AddBlocks", b"")
    tile = root.get("TileEntities", (9, []))
    te_list = tile[1] if isinstance(tile, tuple) else []

    hist = collections.Counter()
    conv_blocks = bytearray(len(blocks))
    conv_data = bytearray(len(data))
    mapped = collections.Counter()
    invalid = 0
    for i in range(len(blocks)):
        b = blocks[i] if isinstance(blocks[i], int) else ord(blocks[i])
        # AddBlocks nibble handling (ids > 255)
        if isinstance(add, (bytes, bytearray)) and len(add) > 0:
            nibble = add[i >> 1]
            extra = (nibble & 0x0F) if (i & 1) == 0 else ((nibble >> 4) & 0x0F)
            b |= extra << 8
        d = data[i] if isinstance(data[i], int) else ord(data[i])
        hist[b] += 1
        if b in SUPPORTED:
            conv_blocks[i] = b & 0xFF
            conv_data[i] = d & 0x0F if d > 15 else d
        else:
            tgt = SUBSTITUTE.get(b, FALLBACK)
            conv_blocks[i] = tgt[0] & 0xFF
            conv_data[i] = tgt[1] & 0x0F
            mapped[(b, tgt[0])] += 1
            if b > 255 or b not in SUBSTITUTE:
                invalid += 1

    total = len(blocks)
    with open(out_json, "w") as f:
        json.dump({
            "name": name,
            "width": w, "height": h, "length": l,
            "blocks": list(conv_blocks),
            "data": list(conv_data),
        }, f)

    with open(out_report, "w") as f:
        f.write("# Conversion report: %s\n\n" % name)
        f.write("- Source: %s\n" % src)
        f.write("- Dimensions: %d x %d x %d (%d blocks)\n" % (w, h, l, total))
        f.write("- Distinct block IDs in source: %d\n" % len(hist))
        f.write("- Tile entities in source: %d (signs/chests kept as blocks only; contents NOT carried)\n" % len(te_list))
        f.write("- Blocks substituted: %d (%.1f%%)\n\n" % (sum(mapped.values()), 100.0 * sum(mapped.values()) / max(1, total)))
        f.write("## Substitutions (source id -> target id, count)\n\n")
        for (b, t), n in sorted(mapped.items(), key=lambda kv: -kv[1]):
            f.write("- %d -> %d : %d\n" % (b, t, n))
        f.write("\n## Source histogram (id: count)\n\n")
        for b, n in hist.most_common():
            f.write("- %d: %d\n" % (b, n))
    print("converted %s: %dx%dx%d, %d substituted of %d" % (name, w, h, l, sum(mapped.values()), total))

if __name__ == "__main__":
    main()
