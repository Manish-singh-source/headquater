# Purchase Return & Sales Return — Client Demo Guide

Is guide mein har demo **shuru se end tak** hai: kaun sa option select karna hai, kya type karna hai, aur kya dikhana/bolna hai.

---

## 0. Demo se pehle (5 minute ki taiyari)

- Browser mein **Ctrl + F5** karke page reload kar lo.
- Purchase return page: `http://127.0.0.1:8000/purchase-returns/create`
- Sales return page: `http://127.0.0.1:8000/sales-returns/create`
- List pages: `/purchase-returns` aur `/sales-returns`
- **Zaroori:** Dispatch (purchase) aur QC (sales) par **asli warehouse stock badalta hai**.
  Agar ye live data hai to demo ke baad stock wapas theek kar do, ya demo ko **Approved** stage tak hi rakho aur **Cancel** kar do.
- Neeche ke stock / remaining numbers us din ke data ke hain. Agar pehle koi return ban chuka hai to numbers thode alag dikhenge, flow wahi rahega.

### Is demo mein kya-kya dikhana hai (ek line mein)

| # | Demo | Kya dikhata hai |
|---|---|---|
| 1 | Purchase — Against Purchase Order | Poore PO ke against return |
| 2 | Purchase — Against Vendor Invoice | Sirf ek vendor invoice ke maal ka return |
| 3 | Purchase — Direct Manual | Bina document ke, SKU se return |
| 4 | Purchase — List, challan PDF | Value, search, logo wala challan |
| 5 | Sales — Against Sales Invoice | Invoice ke against return, receive, QC, complete |
| 6 | Sales — Direct Manual | Bina invoice ke return |

### Client ko 4 baatein zaroor bolna
1. **Rate vendor-wise aata hai** (aur badal sakte ho), isliye "har vendor ka alag rate" ki dikkat nahi.
2. **Zyada return nahi ho sakta.** PO, invoice aur stock, teeno ki limit check hoti hai.
3. **Stock tabhi badalta hai jab maal sach mein move ho** (Dispatch ya QC). Kharab maal alag **Unsellable Stock** mein jaata hai.
4. **Paper trail:** challan aur receipt par Inovizideas ka logo, rate, GST, total aur invoice number aata hai.

---

# PART A — PURCHASE RETURN

Purchase return mein 3 flows hain:

| Flow | Kab use karein |
|---|---|
| **Against Purchase Order** | Poore PO par return |
| **Against Vendor Invoice** | Vendor ke ek invoice ka maal wapas karna ho |
| **Direct Manual** | Koi document nahi, seedha SKU se |

Return ki journey (teeno flows mein):
**Draft → Approved → Dispatched → Vendor Confirmed → Completed** (Direct Manual mein Dispatch par hi Completed ho jaata hai).

---

## Demo 1: Against Purchase Order

**Data:** PO `POM-202612-0043` (K.I.Glassware India Pvt. Ltd), warehouse **Baroda Warehouse 1**.

### Step 1 — Return banana (`/purchase-returns/create`)

| Field | Kya select / type karna hai |
|---|---|
| Flow | **Against Purchase Order** |
| Purchase Order (box mein `0043` type karo) | `POM-202612-0043 — K.I.Glassware India Pvt. Ltd` |
| Source warehouse | Apne aap **Baroda Warehouse 1** aa jaata hai |
| Return date | Aaj ki |
| Vendor Invoice Number | Khali chhod do (ya `KIG-DEMO-01`) |
| Expected settlement | **Credit Note** |
| Main return reason | `Damaged goods received` |

PO chunte hi table aati hai (Received / Already returned / Remaining ke saath). In **3 lines ko tick** karo:

| SKU | Rate (auto aata hai) | Return qty | Amount |
|---|---|---|---|
| B02311 | 285.40 | **2** | 570.80 |
| 5015R1502G0000 | 296.28 | **10** | 2,962.80 |
| B00311 | 277.03 | **5** | 1,385.15 |

- Condition: **Damaged**
- Line reason: `Glass broken in transit`
- Neeche total: **Sub-total ₹4,918.75, GST ₹885.37, Return value ₹5,804.12**

**Dikhane ki baat:** Rate khud aaya hai (vendor ke PI se). Ek rate badlo (jaise B00311 ko 270 karo) to Amount aur total turant badal jaata hai. Demo ke total se milane ke liye wapas 277.03 kar do.

Ab **Submit** dabao. Status **Approved** ho jaata hai.

### Step 2 — List page par dikhao
- Return number, badge **PO**, vendor, warehouse, qty **17**, **Value ₹5,804.12**.
- Row par click karo → line-wise rate aur value.
- Upar search box mein `0043` type karke filter dikhao.

### Step 3 — Approved stage
- **Edit** (qty/rate badal sakte ho) aur **Cancel** (reason maangta hai) dikhao.
- Bolo: *"Abhi tak stock kam nahi hua."*

### Step 4 — Dispatch (yahan stock kam hota hai)
**Dispatch** dabao, confirm karo. Status **Dispatched**. Koi number bharna zaroori nahi.
Challan no., courier, dispatch date **Add / edit details** se kabhi bhi bhar sakte ho.

Stock ka asar (Baroda Warehouse 1):

| SKU | Kitna kam hoga |
|---|---|
| B02311 | −2 |
| 5015R1502G0000 | −10 |
| B00311 | −5 |

### Step 5 — Challan PDF
**View / Print Challan** dabao:
- **Inovizideas ka logo** aur company header (address, GSTIN).
- Vendor ka naam, address, GST; PO reference; dispatch date; reason.
- Table: SKU, product, qty, **rate, GST %, amount**, condition, reason.
- Neeche **Sub-total, GST, Return value**, aur sign ke liye jagah.
- Download ke liye URL ke aakhir mein `?download=1` lagao.

### Step 6 — Vendor confirmed
**Vendor confirmed** dabao.
Bolo: *"Vendor ne maal receive karke confirm kar diya."*

### Step 7 — Complete
**Complete** dabao → **Completed**.
Credit Note aane par **Add / edit details** mein `CN-DEMO-001` likh kar **Save details** → list mein "Ref: CN-DEMO-001".

### Step 8 — Aakhri proof
Wapas PO `POM-202612-0043` chuno. B02311 ka **Already returned** badh gaya aur **Remaining** kam ho gaya.
Bolo: *"Wahi maal dobara return nahi ho sakta."*

---

## Demo 2: Against Vendor Invoice  (sabse achha demo)

**Data:** PO `POM-202612-0046` (K.I.Glassware India Pvt. Ltd), warehouse **Baroda Warehouse 1**.
Is PO par **2 vendor invoices** hain, aur har ek mein alag maal:

| Vendor Invoice | Is invoice ka maal |
|---|---|
| `OPS/2025/2626-CASA2627T0027-L1` | sirf **B25613** (remaining 780, rate 234.10) |
| `OPS/2025/2626-CASA2627T0029-L2` | sirf **B00311** (remaining 408, rate 265.37) |

### Step 1 — Pehle samjhao (30 second)
Bolo: *"Is PO par vendor ne 2 alag invoice bheje the. Ab sirf ek invoice ka maal kharab nikla, to hum sirf usi invoice ke against return banayenge."*

### Step 2 — Return banana

| Field | Kya select / type karna hai |
|---|---|
| Flow | **Against Vendor Invoice** |
| Vendor Invoice No. (box mein `T0027` type karo) | `OPS/2025/2626-CASA2627T0027-L1 — K.I.Glassware (POM-202612-0046)` |
| Source warehouse | Apne aap **Baroda Warehouse 1** |
| Vendor Invoice Number (neeche wala box) | Apne aap bhar jaata hai (lock) |
| Return date | Aaj ki |
| Expected settlement | **Credit Note** |
| Main return reason | `Glass breakage found on opening` |

Table mein sirf **ek line** aati hai: **B25613**, Remaining 780, Rate 234.10, GST 18%.
Upar ek info box mein Vendor, Vendor invoice aur PO likha aata hai.

- Line **tick** karo, Return qty **5**, Condition **Damaged**, Line reason `Glass cracked`.
- Neeche total: **Sub-total ₹1,170.50, GST ₹210.69, Return value ₹1,381.19**.

**Submit** dabao → **Approved**.

### Step 3 — Ye 3 cheezein dikhao (is demo ki khaas baat)
1. **Doosra invoice chuno** (`T0029` type karo): ab sirf **B00311** dikhta hai, B25613 nahi.
   Bolo: *"Har invoice ka alag maal, mix nahi hota."*
2. **Zyada qty:** wapas `T0027` chuno, qty **1000** daalo → Submit par error aata hai ("exceeds remaining 780"). Wapas 5 kar do.
3. **Number se search:** box mein sirf `T0029` type karo, to wahi invoice filter hoke aata hai.

### Step 4 — List page
- Badge **Vendor Invoice** + invoice number, neeche "PO POM-202612-0046".
- Qty 5, **Value ₹1,381.19** (incl. GST ₹210.69).
- Search mein `T0027` type karke dikhao.

### Step 5 — Approved stage
**Edit** aur **Cancel** dikhao. Bolo: *"Abhi stock nahi hila."*

### Step 6 — Dispatch
- **Dispatch** dabao → status **Dispatched**. Challan / courier baad mein **Add / edit details** se.
- Stock ka asar (Baroda Warehouse 1): **B25613 −5**.

### Step 7 — Challan PDF
**View / Print Challan**:
- Inovizideas logo + company header.
- **PO Reference: POM-202612-0046 (against vendor invoice OPS/2025/2626-CASA2627T0027-L1)**.
- Table: B25613, qty 5, rate 234.10, GST 18, amount 1,170.50; neeche **Return value ₹1,381.19**.

### Step 8 — Vendor confirmed aur Complete
- **Vendor confirmed** → **Complete**.
- Credit Note number `CN-VINV-001` **Add / edit details** mein bharo.

### Step 9 — Aakhri proof
Wapas `T0027` invoice chuno. B25613 ka **Already returned = 5**, **Remaining = 775**.
Bolo: *"Is invoice ka maal ab sirf 775 hi return ho sakta hai."*

---

## Demo 3: Direct Manual (purchase)

Jab koi PO ya invoice na ho.

| Field | Kya select / type karna hai |
|---|---|
| Flow | **Direct Manual** |
| Vendor | `K.I.Glassware India Pvt. Ltd` |
| Source warehouse | `Baroda Warehouse 1` |
| Return date | Aaj ki |
| Vendor Invoice Number | `KIG/DEMO/001` (kuch bhi, optional) |
| Expected settlement | Credit Note |
| Main return reason | `Quality issue` |

**Add SKU** dabao:
- SKU: `1016631_2`
- Return qty: **3**, Condition **Damaged**, Line reason `Cracked`

**Dikhane ki baatein:**
- Product ka naam aur **Warehouse stock / Reserved / Available** (jaise 527 / 0 / 527) dikhta hai.
- **Rate 133.78** auto aata hai (is vendor ka last PI rate). Product master mein 159.12 hai. Bolo: *"System vendor ka rate uthata hai, master wala nahi."* Rate badal bhi sakte ho.
- Neeche total (GST ke saath) dikhta hai.
- **Galat row:** qty **9999** daalo → row **laal** ho jaati hai aur Submit disabled. Bolo: *"Stock se zyada return nahi hoga."*
- Excel se bhi ho sakta hai: **Sample Excel** download → **Upload Excel / CSV**, ya **Paste from Excel**
  (columns: SKU, Return Quantity, Condition, Line Reason, Rate, GST %).

**Submit** karo. Bolo: *"Manual return mein stock reserve ho jaata hai, taaki wahi stock dobara use na ho."*

Journey: **Approved → Dispatch** → ek hi step mein **Completed**. Challan aur settlement number baad mein **Add / edit details** se.
Phir **View / Print Challan** (PO line mein likha hota hai "Original PO unavailable (Direct Manual Return)").

---

## Demo 4: Purchase List page (`/purchase-returns`)

- **Search box:** PO number, vendor invoice number, vendor ya return number type karo, rows filter hoti hain.
- Har row mein **Value (₹)** aur GST.
- Flow ke **badge**: PO / Vendor Invoice / Direct Manual.
- Row kholne par line-wise rate aur value.
- Actions status ke hisaab se badalte hain (Edit, Cancel, Dispatch, Vendor confirmed, Complete, Challan).

---

# PART B — SALES RETURN

Sales return mein 2 flows hain:

| Flow | Kab use karein |
|---|---|
| **Against Sales Invoice** | Customer ne invoice ka maal wapas kiya |
| **Direct Manual** | Invoice nahi hai, seedha SKU se |

Journey: **Submit → Save QC → Completed** (sirf 2 step).
Submit ka matlab maal warehouse aa gaya. **Stock QC par badalta hai: Sellable qty bikne wale stock mein, Unsellable qty alag Unsellable Stock mein.**

---

## Demo 5: Against Sales Invoice

**Data:** Invoice `IIPL-9615`, customer **BLINK COMMERCE PRIVATE LIMITED - Lucknow L6**, warehouse **Baroda Warehouse 1**.
Is invoice mein 3 lines hain, har ek 24 qty:

| SKU | Rate | GST |
|---|---|---|
| B25613 | 358.95 | 18% |
| B00311 | 398.74 | 18% |
| 5015R1502G0000 | 435.56 | 18% |

### Step 1 — Pehle samjhao (30 second)
Bolo: *"Customer ne jo maal wapas bheja wo invoice ke against return banta hai. Maal aane par pehle sirf receive hota hai, phir QC hota hai, aur bikne layak stock tabhi badhta hai jab QC mein Sellable qty daali jaye."*

### Step 2 — Return banana (`/sales-returns/create`)

| Field | Kya select / type karna hai |
|---|---|
| Flow | **Against Sales Invoice** |
| Sales Invoice (box mein `9615` type karo) | `IIPL-9615 — BLINK COMMERCE … Lucknow L6` |
| Receiving warehouse | Apne aap **Baroda Warehouse 1** |
| Return date | Aaj ki |
| Sales Invoice Number (neeche wala box) | `IIPL-9615` (optional) |
| Expected settlement | **Credit Note** |
| Main return reason | `Customer returned damaged goods` |

Chunte hi ek box mein **Customer, Sales Order, Warehouse** dikhta hai. Table mein 3 lines aati hain (Invoiced 24 / Already returned 0 / Remaining 24).

In **2 lines ko tick** karo:

| SKU | Return qty | Amount |
|---|---|---|
| B25613 | **4** | 1,435.80 |
| B00311 | **2** | 797.48 |

- Condition: **Damaged**, Line reason: `Broken at customer site`
- Neeche: **Sub-total ₹2,233.28, GST ₹401.99, Return value ₹2,635.27**
- Rate badal ke dikhao (jaise B25613 = 350) — amount aur total turant badalte hain.

**Submit** dabao → status **QC Pending** (maal received maana jaata hai, isliye qty wahi likho jo sach mein aayi).

### Step 3 — List page (`/sales-returns`)
- Return number, badge **Invoice** + `IIPL-9615`, customer, warehouse, qty 6, **Value ₹2,635.27**.
- Row kholne par line-wise rate aur value.
- Search box mein `9615` ya `Lucknow` type karke dikhao.

### Step 4 — QC Pending stage
**Edit** aur **Cancel** (reason ke saath) dikhao. Bolo: *"Abhi stock mein kuch nahi badla."*

### Step 5 — Receipt PDF
**View / Print Receipt**: logo, company header, customer, warehouse, received date, items, rate, GST aur total.

### Step 6 — QC (yahan stock badalta hai)
Har line mein **Sellable** aur **Unsellable** qty likho (dono ka total = received; ek bharo to doosra apne aap bhar jaata hai).

| SKU | Received | Sellable | Unsellable |
|---|---|---|---|
| B25613 | 4 | **4** | 0 |
| B00311 | 1 | 0 | **1** |

**Save QC & Complete** dabao → **Completed**.

Stock ka asar (Baroda Warehouse 1): **B25613 sellable +4**, **B00311 unsellable +1**.

Credit Note number baad mein **Add / edit details** mein bharo.

### Step 7 — Aakhri proof
Wapas `IIPL-9615` chuno. B25613 ka **Already returned = 4**, Remaining = 20.
Bolo: *"Wahi maal dobara return nahi hoga."*

---

## Demo 6: Direct Manual (sales)

Jab invoice na ho.

| Field | Kya select / type karna hai |
|---|---|
| Flow | **Direct Manual** |
| Customer | `BLINK COMMERCE PRIVATE LIMITED - Lucknow L6` |
| Receiving warehouse | `Baroda Warehouse 1` |
| Return date | Aaj ki |
| Sales Invoice Number | `IIPL-9615` (khud type, optional) |
| Expected settlement | Credit Note |
| Main return reason | `Wrong item delivered` |

**Add SKU**: `B25613`, qty **2**, Condition **Damaged**.
- Rate customer ka last invoice rate auto aata hai (358.95), badal sakte ho.
- Neeche total (GST ke saath).
- Excel upload / paste bhi chalta hai (SKU, Return Quantity, Condition, Line Reason, Rate, GST %).

Baaki journey wahi hai: **Submit → Save QC**.

---

## Demo 7: Unsellable Stock (`/unsellable-stock`)

| Action | Kab | Stock ka asar |
|---|---|---|
| **Move to sellable** | Repair / repack ho gaya | Unsellable −, Sellable + |
Neeche **History** mein har movement remark ke saath milta hai.

---

# Important baatein (client puche to)

| Sawal | Jawab |
|---|---|
| Rate kahan se aata hai? | PO flow mein vendor ke PI se, vendor invoice flow mein us invoice se, sales mein invoice se. Manual mein party ka last rate, nahi to product master. Har jagah badal sakte hain. |
| Kya zyada return ho sakta hai? | Nahi. PO / invoice / stock ki limit check hoti hai. |
| Stock kab badalta hai? | Purchase: sirf **Dispatch** par. Sales: sirf **QC** par (sellable aur unsellable alag). |
| Manual purchase return mein stock? | Submit par stock **reserve** hota hai, Dispatch par kam hota hai. Cancel karne par reserve wapas mil jaata hai. |
| Sales return ki value kis qty par? | **Requested qty** par (received qty par nahi). |
| Purane returns ki value? | Purane returns mein value `—` dikhti hai (unka rate save nahi tha). |
| PDF kaise milega? | Challan / Receipt seedha PDF hai. Download ke liye URL ke aakhir mein `?download=1` lagao. |

# Demo ke baad safai
- Banaye hue test returns ko **Cancel** (Approved stage tak) ya **Delete** (Draft) kar do.
- Dispatch ya QC kiya ho to us SKU ka warehouse stock wapas theek kar do.
