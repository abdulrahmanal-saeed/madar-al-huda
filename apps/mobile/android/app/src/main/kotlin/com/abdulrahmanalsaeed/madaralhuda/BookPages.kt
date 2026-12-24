package com.abdulrahmanalsaeed.madaralhuda

import android.content.Context
import android.graphics.Bitmap
import android.graphics.Color
import android.graphics.pdf.PdfRenderer
import android.os.Handler
import android.os.Looper
import android.os.ParcelFileDescriptor
import io.flutter.plugin.common.MethodCall
import io.flutter.plugin.common.MethodChannel
import java.io.ByteArrayOutputStream
import java.io.File
import java.util.concurrent.Executors
import java.util.concurrent.RejectedExecutionException

/**
 * Pages of a saved book, drawn by Android's own PdfRenderer. It opens only
 * files the app saved in its books folder. PdfRenderer allows one page at a
 * time, so everything happens on one thread that is not the screen's.
 */
class BookPages(context: Context) : MethodChannel.MethodCallHandler {
    private val folder = File(context.filesDir, "books-v1").canonicalFile
    private val worker = Executors.newSingleThreadExecutor()
    private val main = Handler(Looper.getMainLooper())
    private val open = HashMap<Int, PdfRenderer>()
    private var last = 0

    override fun onMethodCall(call: MethodCall, result: MethodChannel.Result) {
        val work: () -> Any? = when (call.method) {
            "open" -> {
                { open(call.argument<String>("path")) }
            }
            "draw" -> {
                { draw(call.argument<Int>("id"), call.argument<Int>("page"), call.argument<Int>("width")) }
            }
            "close" -> {
                {
                    open.remove(call.argument<Int>("id"))?.close()
                    null
                }
            }
            else -> return result.notImplemented()
        }
        try {
            worker.execute {
                // A damaged file can fail in many ways, memory included. None may close the app.
                val answer = runCatching(work)
                main.post {
                    answer.fold(result::success) {
                        result.error("book", it.javaClass.simpleName, null)
                    }
                }
            }
        } catch (_: RejectedExecutionException) {
            result.error("book", "closed", null)
        }
    }

    private fun open(path: String?): Map<String, Int> {
        val file = File(requireNotNull(path)).canonicalFile
        require(file.parentFile == folder && file.extension == "pdf")
        val descriptor = ParcelFileDescriptor.open(file, ParcelFileDescriptor.MODE_READ_ONLY)
        val book = try {
            PdfRenderer(descriptor)
        } catch (error: Throwable) {
            descriptor.close()
            throw error
        }
        last += 1
        open[last] = book
        return mapOf("id" to last, "pages" to book.pageCount)
    }

    private fun draw(id: Int?, page: Int?, width: Int?): ByteArray {
        val book = requireNotNull(open[id])
        return book.openPage(requireNotNull(page)).use {
            val (w, h) = bookPageSize(it.width, it.height, requireNotNull(width))
            val picture = Bitmap.createBitmap(w, h, Bitmap.Config.ARGB_8888)
            try {
                // Pages are drawn on nothing; paper is white.
                picture.eraseColor(Color.WHITE)
                it.render(picture, null, null, PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY)
                val out = ByteArrayOutputStream()
                picture.compress(Bitmap.CompressFormat.JPEG, 90, out)
                out.toByteArray()
            } finally {
                picture.recycle()
            }
        }
    }

    fun dispose() {
        try {
            worker.execute {
                open.values.forEach { runCatching { it.close() } }
                open.clear()
            }
        } catch (_: RejectedExecutionException) {
            // Already closed.
        }
        worker.shutdown()
    }
}

/** The size to draw a page at: near [wanted] wide, never more than 8 million points of memory. */
internal fun bookPageSize(pageWidth: Int, pageHeight: Int, wanted: Int): Pair<Int, Int> {
    require(pageWidth > 0 && pageHeight > 0)
    val width = wanted.coerceIn(200, 2400).toDouble()
    val height = width * pageHeight / pageWidth
    val shrink = minOf(1.0, kotlin.math.sqrt(8_000_000.0 / (width * height)))
    return Pair((width * shrink).toInt().coerceAtLeast(1), (height * shrink).toInt().coerceAtLeast(1))
}
