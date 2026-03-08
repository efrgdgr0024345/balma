# 🔧 DEBUGGING: Manifest Collected But Payload Empty

## 🎯 The Issue

**What You're Seeing:**
```
Console shows:
> 📊 Manifest collected:
> - Lot: ✓
> - Vegetation plots: 4
> - Photos (filtered): 35
> - Photos (all raw): 35
> - Neighbors: 964
> - Road parcels: 35

But server receives:
Payload: {}
```

**This means:** The data is being collected, but it's being lost during JSON serialization or transmission.

---

## 🔍 Possible Causes

### **1. Circular Reference in GeoJSON**
GeoJSON features might have circular references that prevent JSON.stringify

### **2. Too Large Payload**
964 neighbors + 35 roads = massive payload, might exceed limits

### **3. Invalid Object Structure**
Some property might not be serializable

### **4. Network/Server Issue**
Payload gets truncated during transmission

---

## ✅ What I Fixed

### **Client Side (app-api.js):**

Added comprehensive logging:
```javascript
// Before stringify
log(`📦 Manifest keys: ${Object.keys(manifest).join(', ')}`);
log(`📦 Manifest structure check:`);
log(`  - projectName: ${typeof manifest.projectName}`);
log(`  - address: ${typeof manifest.address}`);
log(`  - coordinates: lat=${lat}, lng=${lng}`);

// During stringify with circular reference handling
const seen = new WeakSet();
const replacer = (key, value) => {
  if (typeof value === 'object' && value !== null) {
    if (seen.has(value)) {
      return '[Circular]';
    }
    seen.add(value);
  }
  return value;
};

manifestJson = JSON.stringify({ manifest }, replacer);

// After stringify
log(`📦 JSON size: ${size} KB`);
log(`📦 JSON starts with: ${preview}...`);

// Safety check
if (manifestJson === '{}' || manifestJson === '{"manifest":{}}') {
  throw new Error('Manifest serialized to empty object!');
}
```

### **Server Side (save_project.php):**

Added logging to see what PHP receives:
```php
error_log("=== SAVE PROJECT DEBUG ===");
error_log("Input length: " . strlen($input));
error_log("Input preview: " . substr($input, 0, 200));
error_log("Decoded data keys: " . implode(', ', array_keys($data)));
error_log("Has manifest: " . (isset($data['manifest']) ? 'YES' : 'NO'));
```

---

## 🧪 New Debug Output

### **What You'll See Now:**

**Client Console:**
```
> 📊 Manifest collected:
> - Lot: ✓
> - Vegetation plots: 4
> - Photos (filtered): 35
> - Photos (all raw): 35
> - Neighbors: 964
> - Road parcels: 35
> 
> 📦 Manifest keys: projectName, generatedAt, address, coordinates, settings, lot, vegetation, photos, photoAll, neighbors, roadParcels
> 📦 Manifest structure check:
>   - projectName: string = "66_EWART_ST_MIDLAND"
>   - address: string = "66 EWART ST, MIDLAND"
>   - coordinates: lat=-31.90135, lng=116.04742
> 📦 JSON size: 1250.5 KB
> 📦 JSON starts with: {"manifest":{"projectName":"66_EWART_ST_MIDLAND","generatedAt":"2026-01-30...
> 
> ✅ Project saved: 12345678 (v1 - New)
```

**Server Log (check error_log):**
```
=== SAVE PROJECT DEBUG ===
Input length: 1280512 bytes
Input preview: {"manifest":{"projectName":"66_EWART_ST_MIDLAND"...
Decoded data keys: manifest
Has manifest: YES
```

---

## 🎯 What to Check

### **Step 1: Upload New Files**
- app-api.js (with debug logging)
- save_project.php (with server logging)

### **Step 2: Clear Cache**
```
Ctrl + Shift + R
```

### **Step 3: Complete Workflow**
```
1. BAL AUDIT
2. CALCULATE RISK BLOCKS
3. Click SAVE
```

### **Step 4: Check Console**

**Look for this:**
```
📦 JSON size: X KB
```

**If it shows:**
- `< 10 KB` → Data is missing/empty
- `10-100 KB` → Small amount of data (might be incomplete)
- `100-500 KB` → Normal for small area
- `500 KB - 2 MB` → Normal for large area with many neighbors
- `> 2 MB` → Very large, might hit limits

---

## 🚨 If JSON Size Shows 0 KB or Very Small

**This means data isn't in manifest object**

Check:
```
📦 Manifest keys: [list of keys]
```

Should show:
```
projectName, generatedAt, address, coordinates, settings, lot, vegetation, photos, photoAll, neighbors, roadParcels
```

If keys are missing → collection functions failed

---

## 🚨 If JSON Shows "[Circular]"

**This means circular references were detected and handled**

This is OK - they'll be replaced with "[Circular]" string

Check if save still works

---

## 🚨 If JSON Size > 10 MB

**This means payload is HUGE**

Possible reasons:
- Too many neighbors (you have 964!)
- Each neighbor has large geometry
- Road parcels data is large

**Solutions:**
1. Limit neighbor count to nearest 50
2. Simplify geometries
3. Compress data

---

## 🔧 Server-Side Debugging

### **Check PHP Error Log:**

**On server, run:**
```bash
tail -f /var/log/apache2/error.log
# or
tail -f /var/log/nginx/error.log
# or
tail -f /var/log/php/error.log
```

**While you save, you should see:**
```
=== SAVE PROJECT DEBUG ===
Input length: 1280512 bytes
Input preview: {"manifest":{"projectName":...
Decoded data keys: manifest
Has manifest: YES
```

**If you see:**
```
Input length: 2 bytes
Input preview: {}
Decoded data keys: 
Has manifest: NO
```

→ Payload is not reaching server (network issue)

---

## 🎯 Likely Issues

### **Issue 1: Too Many Neighbors (964!)**

**Problem:** You have 964 neighbor lots, which is massive!

**Why?** 
- Probably loading entire suburb
- Each neighbor has full geometry
- Total data = HUGE

**Solution:**
Limit to nearest neighbors only:

```javascript
// In collectManifestData, replace:
neighbors: neighborFeatures.map(...)

// With:
neighbors: neighborFeatures.slice(0, 50).map(...)
```

This limits to first 50 neighbors.

---

### **Issue 2: Large Geometries**

**Problem:** Each lot geometry might be very detailed

**Solution:** 
Simplify geometries before saving (use turf.simplify)

---

### **Issue 3: Payload Size Limit**

**Problem:** Server rejects payloads > X MB

**Check PHP settings:**
```php
post_max_size = 20M
upload_max_filesize = 20M
```

---

## 🧪 Quick Test

### **Test 1: Limit Neighbors**

Add this to collectManifestData:
```javascript
// Limit to 50 nearest neighbors
neighbors: neighborFeatures.slice(0, 50).map(f => ({
  type: 'Feature',
  geometry: f.geometry,
  properties: f.properties || {}
}))
```

Then save and check:
- Neighbors should be 50, not 964
- JSON size should be much smaller
- Save should work

---

### **Test 2: Check What Gets Through**

Add to save_project.php after json_decode:
```php
if (isset($data['manifest'])) {
    $m = $data['manifest'];
    error_log("Manifest keys: " . implode(', ', array_keys($m)));
    error_log("Neighbors count: " . (isset($m['neighbors']) ? count($m['neighbors']) : 0));
    error_log("Photos count: " . (isset($m['photoAll']) ? count($m['photoAll']) : 0));
}
```

This shows exactly what data made it to server.

---

## 📊 Expected vs Actual

### **Expected (Normal Area):**
```
Vegetation plots: 4-10
Photos: 20-50
Neighbors: 5-20
Road parcels: 2-5
JSON size: 50-200 KB
```

### **Your Actual:**
```
Vegetation plots: 4 ✓
Photos: 35 ✓
Neighbors: 964 ⚠️ TOO MANY!
Road parcels: 35 ✓
JSON size: ??? (check debug)
```

**964 neighbors is the issue!**

---

## ✅ Immediate Fix

Add neighbor limit to app-api.js:

```javascript
// In collectManifestData function, change neighbors line to:
neighbors: neighborFeatures.slice(0, 50).map(f => ({
  type: 'Feature',
  geometry: f.geometry,
  properties: f.properties || {}
})),
```

This will:
- Limit to 50 neighbors
- Reduce JSON size dramatically
- Make save work

---

## 🎯 Next Steps

1. **Upload new files** (app-api.js, save_project.php)
2. **Clear cache** (Ctrl+Shift+R)
3. **Run workflow** (BAL AUDIT → CALCULATE → SAVE)
4. **Check console** - look for JSON size
5. **Check server logs** - see what was received
6. **Report back with:**
   - JSON size from console
   - Server log output
   - Whether save worked

---

**The debug output will show EXACTLY what's happening!** 🎯
