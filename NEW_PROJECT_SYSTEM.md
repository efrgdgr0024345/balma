# 🆕 NEW PROJECT SYSTEM - Random IDs + Versioning

## 📦 How It Works Now

### **Project Naming:**
```
Format: 12345678_v1

12345678 = 8-digit random ID
v1, v2, v3 = Version number
```

### **Examples:**
```
45782316_v1  ← First save at a location
45782316_v2  ← Second save at same location (updated)
45782316_v3  ← Third save at same location (updated again)

98234567_v1  ← Different location (new random ID)
```

---

## 🎯 Smart Versioning

### **How It Detects Updates:**

The system checks if you're saving at the **same coordinates** (within 1 meter):

**First Save:**
```
Coordinates: -31.90135, 116.04742
→ Creates: 45782316_v1
```

**Save Again at Same Location:**
```
Coordinates: -31.90135, 116.04742
→ Creates: 45782316_v2 (same ID, new version!)
```

**Save at Different Location:**
```
Coordinates: -31.95000, 116.05000
→ Creates: 98234567_v1 (new ID!)
```

---

## 💾 Save Button

### **What You'll See:**

**First Save (New Project):**
```
✅ Project saved: 45782316_v1 (New)

Alert:
"Project saved!

ID: 45782316
Version: v1
Location: 123 Main St, Perth

You can now load this project anytime."
```

**Second Save (Update):**
```
✅ Project saved: 45782316_v2 (Updated)

Alert:
"Project updated!

ID: 45782316
Version: v2
Location: 123 Main St, Perth

This is an update to an existing project."
```

---

## 📂 Load Modal

### **New Display Format:**

```
╔══════════════════════════════════════════╗
║  #45782316  [v2]                          ║
║  123 Main St, Perth                       ║
║  Saved: 30/01/2026, 2:15:23 PM           ║
║  Plots: 6 | Area: 850 m²                 ║
╚══════════════════════════════════════════╝

╔══════════════════════════════════════════╗
║  #45782316  [v1]                          ║
║  123 Main St, Perth                       ║
║  Saved: 30/01/2026, 1:45:10 PM           ║
║  Plots: 4 | Area: 850 m²                 ║
╚══════════════════════════════════════════╝

╔══════════════════════════════════════════╗
║  #98234567  [v1]                          ║
║  -31.95000, 116.05000                    ║
║  Saved: 29/01/2026, 3:30:00 PM           ║
║  Plots: 8 | Area: 1200 m²                ║
╚══════════════════════════════════════════╝
```

### **What You See:**
- **Project ID** (#45782316) in gray
- **Version badge** (v1, v2, v3) in blue
- **Location name** or coordinates
- **Save timestamp**
- **Plot count and area**

---

## 🗂️ Project Folders

### **Directory Structure:**
```
projects/
  ├── 45782316_v1/
  │   ├── project_manifest.json
  │   └── project_info.json
  ├── 45782316_v2/
  │   ├── project_manifest.json
  │   └── project_info.json
  ├── 45782316_v3/
  │   ├── project_manifest.json
  │   └── project_info.json
  └── 98234567_v1/
      ├── project_manifest.json
      └── project_info.json
```

### **Each Version is Complete:**
Every version folder contains:
- Full project data
- All settings
- All vegetation plots
- All photos
- Complete restore capability

---

## 📊 project_info.json

### **New Format:**
```json
{
  "id": "45782316",
  "name": "45782316_v2",
  "displayName": "123 Main St, Perth",
  "version": 2,
  "savedAt": "2026-01-30T14:15:23+08:00",
  "coordinates": {
    "lat": -31.90135,
    "lng": 116.04742
  },
  "vegetationPlots": 6,
  "lotArea": 850.5
}
```

### **Fields:**
- `id` - 8-digit project ID
- `name` - Full folder name (ID + version)
- `displayName` - Address or coordinates
- `version` - Version number
- `savedAt` - ISO timestamp
- `coordinates` - Exact location
- `vegetationPlots` - Number of plots
- `lotArea` - Lot area in m²

---

## 🔄 Version Workflow

### **Example Timeline:**

**10:00 AM - First Save:**
```
Complete BAL audit
Click 💾 SAVE
→ Creates: 45782316_v1
→ "Project saved! ID: 45782316 Version: v1"
```

**11:30 AM - Add More Plots:**
```
Add 2 more vegetation plots
Click 💾 SAVE
→ Creates: 45782316_v2
→ "Project updated! Version: v2"
```

**2:00 PM - Final Review:**
```
Adjust measurements
Click 💾 SAVE
→ Creates: 45782316_v3
→ "Project updated! Version: v3"
```

**Load Modal Shows:**
- v3 (latest) at top
- v2 below
- v1 below that

You can load ANY version!

---

## 🎯 Address Detection

### **Priority Order:**

1. **Real Address** (if geocoded)
   ```
   displayName: "123 Main St, Perth WA 6000"
   ```

2. **Coordinates** (if no address)
   ```
   displayName: "-31.90135, 116.04742"
   ```

3. **Project ID** (fallback)
   ```
   displayName: "Project 45782316"
   ```

### **Fixes "Unknown" Issue:**
Old system saved as:
```
Unknown_2026-01-30_08-12-05  ❌
```

New system uses:
```
45782316_v1  ✅
```

With proper displayName in the list!

---

## 🔍 Smart Features

### **1. Duplicate Detection:**
Compares coordinates to 5 decimal places (~1 meter accuracy)

### **2. Automatic Versioning:**
Same location = increment version
Different location = new ID

### **3. Legacy Support:**
Old projects still load and display

### **4. Sorted by Date:**
Always shows newest first

---

## 💡 Benefits

### **Easy Identification:**
- Short 8-digit IDs
- Clear version numbers
- No long messy names

### **Version History:**
- Keep all versions
- Load any previous version
- Track changes over time

### **No Duplicates:**
- Same location = same ID
- Easy to find related versions
- Organized by project

### **Clean Folders:**
```
45782316_v1  ← Easy to read
45782316_v2  ← Easy to understand
45782316_v3  ← Easy to manage
```

vs old:
```
123_MAIN_ST_PERTH_WA_6000_2026-01-30_08-12-05  ← Messy!
```

---

## 🧪 Testing

### **Test the System:**

1. **First Save:**
   ```
   BAL AUDIT at: -31.90135, 116.04742
   Click 💾 SAVE
   → Should create [8-digit]_v1
   → Alert shows version info
   ```

2. **Update Same Location:**
   ```
   Don't change coordinates
   Modify something (add plot, etc.)
   Click 💾 SAVE
   → Should create same ID with v2
   → Alert says "Project updated!"
   ```

3. **New Location:**
   ```
   Change to: -31.95000, 116.05000
   Click 💾 SAVE
   → Should create NEW [8-digit]_v1
   → Alert says "New project!"
   ```

4. **Load Modal:**
   ```
   Click 📂 LOAD
   → Should see all projects
   → ID numbers visible
   → Version badges shown
   → Sorted by date (newest first)
   ```

---

## ✅ Summary

**New System:**
- ✅ 8-digit random IDs
- ✅ Automatic versioning (v1, v2, v3)
- ✅ Smart duplicate detection
- ✅ Clean folder names
- ✅ Proper display names
- ✅ Version history
- ✅ No "Unknown" projects

**Old System:**
- ❌ Long folder names
- ❌ Timestamp-based
- ❌ "Unknown" when no address
- ❌ No versioning
- ❌ Hard to identify

**Result: Clean, organized, professional project management!** 🎉
