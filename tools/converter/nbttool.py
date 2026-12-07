"""Minimal NBT reader (gzip-aware) for MCEdit .schematic files. Stdlib only."""
import gzip, struct, io

TAG_End, TAG_Byte, TAG_Short, TAG_Int, TAG_Long = 0, 1, 2, 3, 4
TAG_Float, TAG_Double, TAG_Byte_Array, TAG_String, TAG_List = 5, 6, 7, 8, 9
TAG_Compound, TAG_Int_Array = 10, 11

class Reader:
    def __init__(self, data):
        self.b = io.BytesIO(data)
    def read(self, n):
        d = self.b.read(n)
        if len(d) < n: raise ValueError("truncated NBT")
        return d
    def u8(self): return self.read(1)[0]
    def i8(self):
        v = self.u8(); return v - 256 if v > 127 else v
    def i16(self): return struct.unpack(">h", self.read(2))[0]
    def i32(self): return struct.unpack(">i", self.read(4))[0]
    def i64(self): return struct.unpack(">q", self.read(8))[0]
    def f32(self): return struct.unpack(">f", self.read(4))[0]
    def f64(self): return struct.unpack(">d", self.read(8))[0]
    def string(self):
        n = self.i16()
        return self.read(n).decode("utf-8", "replace")
    def payload(self, tag):
        if tag == TAG_Byte: return self.i8()
        if tag == TAG_Short: return self.i16()
        if tag == TAG_Int: return self.i32()
        if tag == TAG_Long: return self.i64()
        if tag == TAG_Float: return self.f32()
        if tag == TAG_Double: return self.f64()
        if tag == TAG_Byte_Array:
            n = self.i32(); return self.read(n)
        if tag == TAG_String: return self.string()
        if tag == TAG_List:
            item = self.u8(); n = self.i32()
            return (item, [self.payload(item) for _ in range(n)])
        if tag == TAG_Compound:
            out = {}
            while True:
                t = self.u8()
                if t == TAG_End: break
                name = self.string()
                out[name] = self.payload(t)
            return out
        if tag == TAG_Int_Array:
            n = self.i32(); return [self.i32() for _ in range(n)]
        raise ValueError("unknown tag %d" % tag)

def load(path):
    raw = open(path, "rb").read()
    try:
        data = gzip.decompress(raw)
    except Exception:
        data = raw
    r = Reader(data)
    t = r.u8()
    if t != TAG_Compound: raise ValueError("root not compound")
    r.string()  # root name
    return r.payload(TAG_Compound)
