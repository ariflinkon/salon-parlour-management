package bd.salonparlour.app;

import android.Manifest;
import android.annotation.SuppressLint;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothManager;
import android.bluetooth.BluetoothSocket;
import android.content.Context;
import android.os.Build;
import android.os.Bundle;
import android.os.CancellationSignal;
import android.os.ParcelFileDescriptor;
import android.print.PageRange;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.util.Base64;
import com.getcapacitor.JSArray;
import com.getcapacitor.JSObject;
import com.getcapacitor.PermissionState;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;
import java.io.IOException;
import java.io.OutputStream;
import java.util.UUID;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/** Receipts on a paired Bluetooth printer, and everything else through the print window of the phone. */
@CapacitorPlugin(name = "Paper", permissions = { @Permission(alias = "bluetooth", strings = { Manifest.permission.BLUETOOTH_CONNECT }) })
public class PaperPlugin extends Plugin {

    /** The serial port of classic Bluetooth, which small receipt printers use. */
    private static final UUID SERIAL = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB");
    private static final int PIECE = 512;

    // One after the other, so two receipts never mix on the paper.
    private final ExecutorService line = Executors.newSingleThreadExecutor();

    @PluginMethod
    public void printers(PluginCall call) {
        if (allowed(call)) list(call);
    }

    @PluginMethod
    public void write(PluginCall call) {
        if (allowed(call)) send(call);
    }

    private boolean allowed(PluginCall call) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.S || getPermissionState("bluetooth") == PermissionState.GRANTED) return true;
        requestPermissionForAlias("bluetooth", call, "answered");
        return false;
    }

    @PermissionCallback
    private void answered(PluginCall call) {
        if (getPermissionState("bluetooth") != PermissionState.GRANTED) call.reject("Bluetooth is not allowed.", "DENIED");
        else if ("write".equals(call.getMethodName())) send(call);
        else list(call);
    }

    private BluetoothAdapter adapter(PluginCall call) {
        BluetoothManager manager = (BluetoothManager) getContext().getSystemService(Context.BLUETOOTH_SERVICE);
        BluetoothAdapter adapter = manager == null ? null : manager.getAdapter();
        if (adapter != null && adapter.isEnabled()) return adapter;
        call.reject("Bluetooth is off.", "OFF");
        return null;
    }

    @SuppressLint("MissingPermission")
    private void list(PluginCall call) {
        BluetoothAdapter adapter = adapter(call);
        if (adapter == null) return;
        JSArray printers = new JSArray();
        for (BluetoothDevice device : adapter.getBondedDevices()) {
            JSObject one = new JSObject();
            one.put("id", device.getAddress());
            one.put("name", device.getName() == null ? device.getAddress() : device.getName());
            printers.put(one);
        }
        JSObject answer = new JSObject();
        answer.put("printers", printers);
        call.resolve(answer);
    }

    @SuppressLint("MissingPermission")
    private void send(PluginCall call) {
        String id = call.getString("id", "");
        String data = call.getString("data", "");
        BluetoothAdapter adapter = adapter(call);
        if (adapter == null) return;
        if (!BluetoothAdapter.checkBluetoothAddress(id)) {
            call.reject("There is no such printer.", "PRINTER");
            return;
        }
        line.execute(() -> {
            try (BluetoothSocket socket = adapter.getRemoteDevice(id).createRfcommSocketToServiceRecord(SERIAL)) {
                socket.connect();
                byte[] bytes = Base64.decode(data, Base64.DEFAULT);
                OutputStream out = socket.getOutputStream();
                for (int from = 0; from < bytes.length; from += PIECE) out.write(bytes, from, Math.min(PIECE, bytes.length - from));
                out.flush();
                // Closing at once would cut off what the printer has not read yet.
                Thread.sleep(Math.min(5000, 400 + bytes.length / 15));
                call.resolve();
            } catch (IOException | IllegalArgumentException e) {
                call.reject("The printer did not answer.", "PRINTER", e);
            } catch (InterruptedException e) {
                Thread.currentThread().interrupt();
                call.reject("The printing was stopped.", "PRINTER", e);
            }
        });
    }

    @PluginMethod
    public void print(PluginCall call) {
        String name = call.getString("name", "Salon");
        Integer width = call.getInt("width");
        Integer height = call.getInt("height");
        getActivity().runOnUiThread(() -> {
            PrintManager manager = (PrintManager) getActivity().getSystemService(Context.PRINT_SERVICE);
            PrintAttributes.MediaSize size = width == null || height == null ? PrintAttributes.MediaSize.ISO_A4 : new PrintAttributes.MediaSize("own", width + " × " + height + " mm", mils(width), mils(height));
            PrintDocumentAdapter page = getBridge().getWebView().createPrintDocumentAdapter(name);
            manager.print(name, new Told(page, call), new PrintAttributes.Builder().setMediaSize(size).setMinMargins(PrintAttributes.Margins.NO_MARGINS).build());
        });
    }

    private static int mils(int millimetres) {
        return Math.round(millimetres / 25.4f * 1000);
    }

    @Override
    protected void handleOnDestroy() {
        line.shutdown();
    }

    /** The page as the web view gives it. Only says when the print window has closed, for until then the page has to stay as it is. */
    private static class Told extends PrintDocumentAdapter {

        private final PrintDocumentAdapter page;
        private final PluginCall call;

        Told(PrintDocumentAdapter page, PluginCall call) {
            this.page = page;
            this.call = call;
        }

        @Override
        public void onStart() {
            page.onStart();
        }

        @Override
        public void onLayout(PrintAttributes before, PrintAttributes after, CancellationSignal cancel, LayoutResultCallback done, Bundle extras) {
            page.onLayout(before, after, cancel, done, extras);
        }

        @Override
        public void onWrite(PageRange[] pages, ParcelFileDescriptor to, CancellationSignal cancel, WriteResultCallback done) {
            page.onWrite(pages, to, cancel, done);
        }

        @Override
        public void onFinish() {
            page.onFinish();
            call.resolve();
        }
    }
}
